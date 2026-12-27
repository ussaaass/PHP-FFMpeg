<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Storage;

use FFMpeg\Storage\{MultipartUploader, ObjectStorage, ObjectTarget, PartPage, S3ObjectStorage, StoredPart, UploadCheckpoint, UploadException, UploadOptions, UploadTransfer};
use PHPUnit\Framework\TestCase;
use FFMpeg\Storage\TransferControl;
use Symfony\Component\Process\{InputStream, Process};

final class ObjectUploadTest extends TestCase
{
    private const PART = 5242880;
    private const BYTES = 15728657;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/f25-test-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/private', 0700, true);
        mkdir($this->root.'/remote', 0700);
    }

    protected function tearDown(): void
    {
        if (getenv('F25_KEEP_FIXTURES') === 'yes') {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testCancellationAfterPartRetainsConfirmedBytesAndResumeDoesNotResend(): void
    {
        $this->source(self::PART + 1);
        $storage = new FileObjectStorage($this->root.'/remote');
        $job = new UploadCheckpoint($this->root.'/private', 'control', random_bytes(32));
        $target = new ObjectTarget('test-bucket', 'media');
        $uploader = new MultipartUploader($storage, new UploadOptions(1, self::PART));
        $progress = [];
        $control = new TransferControl(static function () use (&$progress): ?string {
            return ($progress['confirmedParts'] ?? 0) === 1 ? 'cancelled' : null;
        }, observe: static function (array $event) use (&$progress): void { $progress = $event; });
        try {
            $uploader->upload($this->root.'/input', $target, $job, control: $control);
            self::fail('Cancellation ignored');
        } catch (UploadException $error) {
            self::assertSame('cancelled', $error->reason());
            self::assertSame('uploading', $job->status()->state());
            self::assertSame(self::PART, $progress['confirmedBytes']);
            self::assertGreaterThan(0, $progress['etaSeconds']);
            self::assertLessThan(100, $progress['percent']);
        }
        $result = $uploader->resume($this->root.'/input', $target, $job);
        self::assertSame('verified', $result->status()->state());
        self::assertSame(1, $result->metrics()['submittedBytes']);
        self::assertSame(self::PART, $result->metrics()['reusedBytes']);
    }

    public function testObserverFailureAfterVerificationDoesNotRepeatCommit(): void
    {
        $this->source(27);
        $storage = new FileObjectStorage($this->root.'/remote');
        $job = new UploadCheckpoint($this->root.'/private', 'control', random_bytes(32));
        $target = new ObjectTarget('test-bucket', 'media');
        $uploader = new MultipartUploader($storage);
        $control = new TransferControl(observe: static function (array $event): void {
            if ($event['percent'] === 100) throw new \RuntimeException('private observer data');
        });
        try {
            $uploader->upload($this->root.'/input', $target, $job, control: $control);
            self::fail('Observer failure ignored');
        } catch (UploadException $error) {
            self::assertSame('observer_failed', $error->reason());
            self::assertStringNotContainsString('private observer data', $error->getMessage());
            self::assertSame('verified', $job->status()->state());
        }
        $result = $uploader->resume($this->root.'/input', $target, $job);
        self::assertSame(0, $result->metrics()['submittedBytes']);
        self::assertSame(27, $result->metrics()['readbackBytes']);
    }

    /** @dataProvider plans */
    public function testUploadAndReadBack(int $bytes, int $threshold, array $numbers): void
    {
        $this->source($bytes);
        $result = $this->worker(threshold: $threshold);
        self::assertSame($numbers, $result['parts']);
        $this->assertVerified($result, $bytes);
        self::assertSame($numbers, $this->partNumbers());
        self::assertSame($bytes, $result['metrics']['submittedBytes']);
        self::assertSame($bytes, $result['metrics']['readbackBytes']);
        self::assertLessThanOrEqual(self::PART, $result['metrics']['spoolPeakBytes']);
    }

    public static function plans(): array
    {
        return [[0, 1, []], [27, 100, []], [self::PART, 1, [1]], [2 * self::PART, 1, [1, 2]],
            [self::BYTES, 1, [1, 2, 3, 4]]];
    }

    /** @dataProvider verificationConflicts */
    public function testStrictReadbackIdentityOrContentConflict(string $fault, int $threshold, int $reads): void
    {
        $this->source(27);
        $result = $this->worker(fault: $fault, exit: 11, threshold: $threshold, retries: 2);
        self::assertSame('conflict', $result['state']);
        self::assertNull($result['object']);
        self::assertSame($reads, $this->countOp('read'));
        self::assertSame($threshold === 1 ? 1 : 0, $this->countOp('complete'));
        self::assertSame($threshold === 1 ? 0 : 1, $this->countOp('put'));
        $requests = $this->requests();
        self::assertSame('conflict', $this->worker('resume', exit: 11, threshold: $threshold)['state']);
        self::assertSame($requests, $this->requests());
    }

    public static function verificationConflicts(): array
    {
        return ['GET version' => ['returned-version', 100, 1], 'last HEAD version' => ['final-version', 100, 1],
            'last HEAD missing' => ['final-missing', 100, 1], 'multipart version' => ['final-version', 1, 1],
            'retry version' => ['short-then-version', 100, 2], 'retry checksum' => ['short-then-corrupt', 100, 2]];
    }

    public function testShortReadRetriesFromStartAndCountsDiscardedBytes(): void
    {
        $this->source(27);
        $result = $this->worker(fault: 'short-twice', threshold: 100, retries: 2);
        $this->assertVerified($result, 27);
        self::assertSame(['head', 'put', 'head', 'read', 'read', 'read', 'head'], array_column($this->requests(), 0));
        self::assertSame(7, $result['metrics']['requests']);
        self::assertSame(45, $result['metrics']['readbackBytes']);
        self::assertSame(27, $result['metrics']['submittedBytes']);
    }

    /** @dataProvider shortReadRecovery */
    public function testFreshProcessRecoversShortRead(string $mode, int $threshold, int $retries): void
    {
        $this->source(27);
        if ($mode === 'resume') {
            self::assertSame('completion_unknown', $this->worker(fault: 'complete-lost', exit: 11, threshold: $threshold)['state']);
        }
        $failed = $this->worker($mode, 'short', exit: 10, threshold: $threshold, retries: $retries);
        self::assertSame('short_read', $failed['reason']);
        self::assertSame('verifying', $failed['state']);
        self::assertNull($failed['object']);
        self::assertSame(7 + 11 * $retries, $failed['metrics']['readbackBytes']);
        self::assertSame(($mode === 'resume' ? 2 : ($threshold === 1 ? 8 : 4)) + $retries, $failed['metrics']['requests']);
        self::assertSame($mode === 'resume' ? 0 : 27, $failed['metrics']['submittedBytes']);
        self::assertSame(1 + $retries, $this->countOp('read'));
        $before = count($this->requests());

        $resumed = $this->worker('resume', threshold: $threshold);
        $this->assertVerified($resumed, 27);
        self::assertNotSame($failed['pid'], $resumed['pid']);
        self::assertSame($failed['attempt'] + 1, $resumed['attempt']);
        self::assertGreaterThan($failed['revision'], $resumed['revision']);
        self::assertSame(['head', 'read', 'head'], array_column(array_slice($this->requests(), $before), 0));
        self::assertSame(0, $resumed['metrics']['submittedBytes']);
        self::assertSame(27, $resumed['metrics']['readbackBytes']);
        self::assertSame(3, $resumed['metrics']['requests']);
        self::assertSame($threshold === 1 ? 1 : 0, $this->countOp('create'));
        self::assertSame($threshold === 1 ? [1] : [], $this->partNumbers());
        self::assertSame($threshold === 1 ? 1 : 0, $this->countOp('complete'));
        self::assertSame($threshold === 1 ? 0 : 1, $this->countOp('put'));
        self::assertSame(4, $this->countOp('head'));
    }

    public static function shortReadRecovery(): array
    {
        return ['Put' => ['upload', 100, 0], 'Multipart' => ['upload', 1, 2], 'lost Complete' => ['resume', 1, 0]];
    }

    /** @dataProvider interruptedSnapshots */
    public function testInterruptedSnapshotCannotBeRebound(int $threshold, int $bytes, string $replacement, bool $lost): void
    {
        $this->source($bytes);
        if ($lost) {
            self::assertSame('completion_unknown', $this->worker(fault: 'complete-lost', exit: 11, threshold: $threshold)['state']);
        }
        $first = $this->worker($lost ? 'resume' : 'upload', 'short', exit: 10, threshold: $threshold);
        self::assertSame('short_read', $first['reason']);
        self::assertSame('verifying', $first['state']);
        self::assertNull($first['object']);
        self::assertSame(7, $first['metrics']['readbackBytes']);
        $requests = $this->requests();
        $before = stat($this->object());
        $digest = hash_file('sha256', $this->object());

        $second = $this->worker('resume', $replacement, exit: 11, threshold: $threshold);
        self::assertNotSame($first['pid'], $second['pid']);
        self::assertSame('conflict', $second['state']);
        self::assertNull($second['object']);
        self::assertSame(1, $second['metrics']['requests']);
        self::assertSame(0, $second['metrics']['readbackBytes']);
        self::assertSame(0, $second['metrics']['submittedBytes']);
        self::assertSame(array_merge($requests, [['head', null, null]]), $this->requests());
        self::assertSame($threshold === 1 ? range(1, (int) ceil($bytes / self::PART)) : [], $this->partNumbers());
        self::assertSame($digest, hash_file('sha256', $this->object()));
        self::assertSame($before['ino'], stat($this->object())['ino']);
    }

    public static function interruptedSnapshots(): array
    {
        return ['Put 01' => [100, 27, 'version-01', false], 'Put 2' => [100, 27, 'version-2', false],
            'one part' => [1, 27, 'version-01', false], 'three parts' => [1, 2 * self::PART + 17, 'version-2', false],
            'lost Complete' => [1, 27, 'version-2', true]];
    }

    /** @dataProvider snapshotIdentityChanges */
    public function testResumeChecksEverySnapshotField(string $firstFault, string $secondFault, ?string $version, int $readBytes): void
    {
        $this->source(27);
        $first = $this->worker(fault: $firstFault, exit: 10, threshold: 100);
        self::assertSame($version, $first['evidence']['version']);
        self::assertSame(27, $first['evidence']['bytes']);
        $resume = $this->worker('resume', $secondFault, exit: 11, threshold: 100);
        self::assertSame('conflict', $resume['state']);
        self::assertNull($resume['object']);
        self::assertSame($readBytes, $resume['metrics']['readbackBytes']);
        self::assertSame($readBytes === 0 ? 1 : 2, $resume['metrics']['requests']);
        self::assertSame(0, $resume['metrics']['submittedBytes']);
        self::assertSame(1, $this->countOp('put'));
    }

    public static function snapshotIdentityChanges(): array
    {
        return [['short-100', 'version-1e2', '100', 0], ['short-absent', 'version-null', null, 0],
            ['short', 'etag-swap', '1', 0], ['short', 'marker-swap', '1', 0], ['short', 'length-swap', '1', 0],
            ['short', 'read-corrupt', '1', 27]];
    }

    /** @dataProvider repeatedRecovery */
    public function testRepeatedShortReadsRetainFirstSnapshot(string $lastFault, int $lastExit): void
    {
        $this->source(27);
        $first = $this->worker(fault: 'short', exit: 10, threshold: 100);
        $second = $this->worker('resume', 'short', exit: 10, threshold: 100);
        self::assertSame($first['evidence'], $second['evidence']);
        self::assertSame($first['checkpointBytes'], $second['checkpointBytes']);
        self::assertSame(1, $second['metrics']['checkpointWrites']);
        self::assertSame(7, $second['metrics']['readbackBytes']);
        $last = $this->worker('resume', $lastFault, exit: $lastExit, threshold: 100);
        self::assertSame(3, $last['attempt']);
        self::assertSame(0, $last['metrics']['submittedBytes']);
        self::assertSame($lastExit === 0 ? 27 : 0, $last['metrics']['readbackBytes']);
        self::assertSame($lastExit === 0 ? 'verified' : 'conflict', $last['state']);
        self::assertSame(1, $this->countOp('put'));
    }

    public static function repeatedRecovery(): array { return [['', 0], ['version-2', 11]]; }

    /** @dataProvider snapshotWindows */
    public function testSnapshotSurvivesVerificationWindow(string $fault, int $exit, bool $pinned, array $requests): void
    {
        $this->source(27);
        $this->worker(fault: $fault, exit: $exit, threshold: 100);
        $path = $this->root.'/private/job.json';
        $state = json_decode(substr(file_get_contents($path), 65), true, 12, JSON_THROW_ON_ERROR);
        self::assertSame('verifying', $state['state']);
        self::assertNull($state['object']);
        self::assertSame($pinned ? '1' : null, $state['evidence']['version'] ?? null);
        self::assertSame($requests, array_column($this->requests(), 0));
        if (is_file($this->root.'/private/previous')) {
            self::assertFileEquals($this->root.'/private/previous', $path);
        }
        $changed = $pinned && $fault !== 'exit-before-get';
        $resume = $this->worker('resume', $changed ? 'version-2' : '', exit: $changed ? 11 : 0, threshold: 100);
        self::assertSame($changed ? 'conflict' : 'verified', $resume['state']);
        self::assertSame($changed ? 1 : 3, $resume['metrics']['requests']);
        self::assertSame(0, $resume['metrics']['submittedBytes']);
        self::assertSame(1, $this->countOp('put'));
    }

    public static function snapshotWindows(): array
    {
        $before = ['head', 'put', 'head'];
        return [['exit-before-snapshot', 76, false, $before], ['snapshot-write', 10, false, $before],
            ['exit-before-get', 77, true, $before], ['exit-in-get', 78, true, [...$before, 'read']],
            ['exit-before-final-head', 79, true, [...$before, 'read', 'head']],
            ['exit-before-verified', 80, true, [...$before, 'read', 'head']],
            ['verified-write', 10, true, [...$before, 'read', 'head']]];
    }

    /** @dataProvider badEvidence */
    public function testRejectsMalformedSnapshot(string $damage): void
    {
        $this->source(27);
        $this->worker(fault: 'short', exit: 10, threshold: 100);
        $path = $this->root.'/private/job.json';
        [$mac, $json] = explode("\n", file_get_contents($path), 2);
        $state = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        switch ($damage) {
            case 'mac':
                $state['evidence']['version'] = '2';
                break;
            case 'type':
                $state['evidence']['version'] = 1;
                break;
            case 'missing':
                unset($state['evidence']['version']);
                break;
            case 'extra':
                $state['evidence']['unknown'] = true;
                break;
            case 'length':
                $state['evidence']['bytes'] = 26;
                break;
            case 'run':
                $state['evidence']['marker'] = str_repeat('1', 64);
                break;
            case 'phase':
                $state['state'] = 'ready';
                break;
            case 'verified':
                $state['state'] = 'verified';
                break;
        }
        $this->writeFixtureCheckpoint($state, $damage === 'mac' ? $mac : null);
        $this->expectExceptionMessage('invalid_checkpoint');
        $this->checkpoint()->status();
    }

    public static function badEvidence(): array
    {
        return [['mac'], ['type'], ['missing'], ['extra'], ['length'], ['run'], ['phase'], ['verified']];
    }

    /** @dataProvider legacyStates */
    public function testLegacyCheckpointPolicy(string $fault, int $firstExit, int $threshold, string $phase, string $resumeFault,
        int $resumeExit, string $expected, bool $unchanged): void
    {
        $this->source(27);
        $this->worker(fault: $fault, exit: $firstExit, threshold: $threshold);
        $path = $this->root.'/private/job.json';
        $old = json_decode(substr(file_get_contents($path), 65), true, 12, JSON_THROW_ON_ERROR);
        self::assertSame($phase, $old['state']);
        $old['schema'] = 'f25/1';
        unset($old['evidence']);
        $this->writeFixtureCheckpoint($old);
        $before = file_get_contents($path);
        $requests = $this->requests();
        $resume = $this->worker('resume', $resumeFault, exit: $resumeExit, threshold: $threshold);
        self::assertSame($expected, $resume['reason'] ?? $resume['state']);
        if ($unchanged) {
            self::assertSame($before, file_get_contents($path));
            self::assertSame($requests, $this->requests());
        } else {
            $next = json_decode(substr(file_get_contents($path), 65), true, 12, JSON_THROW_ON_ERROR);
            self::assertSame('f25/2', $next['schema']);
            self::assertSame($old['run'], $next['run']);
        }
    }

    public static function legacyStates(): array
    {
        return [
            ['ready-write', 10, 100, 'ready', '', 0, 'verified', false],
            ['create-lost', 11, 1, 'initiating', '', 11, 'initiating', false],
            ['fail-1', 10, 1, 'uploading', '', 0, 'verified', false],
            ['exit-complete', 75, 1, 'completing', '', 0, 'verified', false],
            ['complete-lost', 11, 1, 'completion_unknown', '', 0, 'verified', false],
            ['short', 10, 100, 'verifying', '', 10, 'legacy_snapshot_unknown', true],
            ['', 0, 100, 'verified', '', 0, 'verified', false],
            ['', 0, 100, 'verified', 'version-2', 11, 'conflict', false],
            ['read-corrupt', 11, 100, 'conflict', '', 11, 'conflict', true],
            ['', 0, 100, 'verified', 'migration-write', 10, 'checkpoint_io', true],
        ];
    }

    private function writeFixtureCheckpoint(array $state, ?string $mac = null): void
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $mac ??= hash_hmac('sha256', "php-ffmpeg:f25/1\0job\0".$json, str_repeat('f25-test-key-', 4));
        file_put_contents($this->root.'/private/job.json', $mac."\n".$json);
    }

    public function testReverificationShortReadKeepsOnlyTheHistoricalReceipt(): void
    {
        $this->source(27);
        $original = $this->worker(threshold: 100);
        $failed = $this->worker('resume', 'short', exit: 10, threshold: 100);
        self::assertSame('short_read', $failed['reason']);
        self::assertSame('verified', $failed['state']);
        self::assertSame($original['object'], $failed['object']);
        self::assertSame(2, $failed['metrics']['requests']);
        self::assertSame(7, $failed['metrics']['readbackBytes']);
        $result = $this->worker('resume', 'version-01', exit: 11, threshold: 100);
        self::assertSame('conflict', $result['state']);
        self::assertNull($result['object']);
        self::assertSame(1, $result['metrics']['requests']);
        self::assertSame(1, $this->countOp('put'));
        self::assertSame(2, $this->countOp('read'));
    }

    public function testObservedCompletionDoesNotSubmitAgainWhenTheObjectLaterDisappears(): void
    {
        $this->source(27);
        self::assertSame('completion_unknown', $this->worker(fault: 'put-lost', exit: 11, threshold: 100)['state']);
        $failed = $this->worker('resume', 'short', exit: 10, threshold: 100);
        self::assertSame('short_read', $failed['reason']);
        self::assertSame('verifying', $failed['state']);
        $before = count($this->requests());
        $missing = $this->worker('resume', 'missing', exit: 11, threshold: 100);
        self::assertSame('verifying', $missing['state']);
        self::assertNull($missing['object']);
        self::assertSame([['head', null, null]], array_slice($this->requests(), $before));
        self::assertSame(1, $missing['metrics']['requests']);
        self::assertSame(0, $missing['metrics']['submittedBytes']);
        self::assertSame(1, $this->countOp('put'));
        $this->assertVerified($this->worker('resume', threshold: 100), 27);
    }

    public function testOverlongReadIsAnInvalidResponseWithoutRetry(): void
    {
        $this->source(27);
        $failed = $this->worker(fault: 'oversize', exit: 10, threshold: 100, retries: 2);
        self::assertSame('invalid_response', $failed['reason']);
        self::assertSame('verifying', $failed['state']);
        self::assertNull($failed['object']);
        self::assertSame(28, $failed['metrics']['readbackBytes']);
        self::assertSame(1, $this->countOp('read'));
    }

    /** @dataProvider interruptions */
    public function testFreshProcessResumesAfterPartFailure(string $fault, int $exit, array $confirmed, array $requests, int $reused, int $submitted): void
    {
        $this->source(self::BYTES);
        $first = $this->worker(fault: $fault, exit: $exit);
        if ($exit === 10) {
            self::assertSame('transport_error', $first['reason']);
        }
        self::assertSame($confirmed, $this->checkpoint()->status()->confirmedParts());
        $second = $this->worker('resume');
        $this->assertVerified($second, self::BYTES);
        self::assertSame(2, $second['attempt']);
        if (isset($first['pid'])) {
            self::assertNotSame($first['pid'], $second['pid']);
        }
        self::assertSame($requests, $this->partNumbers());
        self::assertSame($submitted, $second['metrics']['submittedBytes']);
        self::assertSame($reused * self::PART, $second['metrics']['reusedBytes']);
        self::assertSame(1, $this->countOp('create'));
        self::assertSame(1, $this->countOp('complete'));
    }

    public static function interruptions(): array
    {
        return [
            ['fail-1', 10, [], [1, 1, 2, 3, 4], 0, self::BYTES],
            ['fail-2', 10, [1], [1, 2, 2, 3, 4], 1, self::BYTES - self::PART],
            ['fail-4', 10, [1, 2, 3], [1, 2, 3, 4, 4], 3, 17],
            ['exit-2', 73, [1], [1, 2, 3, 4], 2, self::BYTES - 2 * self::PART],
        ];
    }

    /** @dataProvider completionWindows */
    public function testCompletionWindows(string $fault, int $exit, string $phase, int $completes): void
    {
        $this->source(self::BYTES);
        $first = $this->worker(fault: $fault, exit: $exit);
        $before = $this->checkpoint()->status();
        self::assertSame($phase, $before->state());
        self::assertSame([1, 2, 3, 4], $before->confirmedParts());
        self::assertNull($before->verifiedObject());
        if ($fault === 'checkpoint-write') {
            self::assertSame('checkpoint_io', $first['reason']);
            self::assertSame(8, $before->revision());
            self::assertSame([], glob($this->root.'/private/*.tmp-*'));
        }
        $result = $this->worker('resume');
        $this->assertVerified($result, self::BYTES);
        self::assertGreaterThan($before->revision(), $result['revision']);
        self::assertSame(0, $result['metrics']['submittedBytes']);
        self::assertSame([1, 2, 3, 4], $this->partNumbers());
        self::assertSame($completes, $this->countOp('complete'));
        self::assertSame(1, $this->countOp('create'));
        $again = $this->worker('resume');
        $this->assertVerified($again, self::BYTES);
        self::assertSame($completes, $this->countOp('complete'));
        self::assertSame('existing_job', $this->worker(exit: 10)['reason']);
    }

    public static function completionWindows(): array
    {
        return [['before-complete', 74, 'completing', 2], ['complete-lost', 11, 'completion_unknown', 1],
            ['exit-complete', 75, 'completing', 1], ['checkpoint-write', 10, 'completing', 1]];
    }

    public function testPutResponseLostThenReadBackWithoutAnotherPut(): void
    {
        $this->source(27);
        self::assertSame('completion_unknown', $this->worker(fault: 'put-lost', exit: 11, threshold: 100)['state']);
        $this->assertVerified($this->worker('resume', threshold: 100), 27);
        self::assertSame(1, $this->countOp('put'));
    }

    public function testLostCreateIsFencedAndRetriesAreBoundedToParts(): void
    {
        $this->source(self::BYTES);
        self::assertSame('initiating', $this->worker(fault: 'create-lost', exit: 11, retries: 2)['state']);
        self::assertSame('initiating', $this->worker('resume', exit: 11)['state']);
        self::assertSame(1, $this->countOp('create'));
        self::assertFileExists($this->session().'/marker');

        $attempt = $this->worker(fault: 'fail-2', exit: 10, job: 'retry', key: 'retry.bin', retries: 2);
        self::assertSame([1, 2, 2, 2], $this->partNumbers());
        self::assertSame([1], $attempt['parts']);
        self::assertSame(2 * self::PART, $attempt['metrics']['retransmittedBytes']);
    }

    public function testSourceMutationDuringUploadNeverCommits(): void
    {
        $this->source(self::BYTES);
        $before = stat($this->root.'/input');
        $result = $this->worker(fault: 'mutate', exit: 10);
        self::assertSame('source_changed', $result['reason']);
        self::assertSame('uploading', $result['state']);
        clearstatcache(true, $this->root.'/input');
        self::assertSame($before['size'], filesize($this->root.'/input'));
        self::assertTrue(touch($this->root.'/input', $before['mtime']));
        self::assertSame('identity_conflict', $this->worker('resume', exit: 10)['reason']);
        self::assertSame(0, $this->countOp('complete'));
        self::assertFileDoesNotExist($this->object());
    }

    public function testWrongDestinationAndPlanFailBeforeNetwork(): void
    {
        $this->source(self::BYTES);
        $this->worker(fault: 'fail-2', exit: 10);
        $requests = $this->requests();
        foreach ([['bucket' => 'other-bucket'], ['key' => 'other.bin'], ['scope' => 'other-endpoint'],
            ['part' => self::PART + 1], ['threshold' => self::BYTES + 1]] as $override) {
            self::assertSame('identity_conflict', $this->worker('resume', ...(['exit' => 10] + $override))['reason']);
        }
        self::assertSame($requests, $this->requests());
    }

    public function testMissingOrDifferentRemotePartsAreNotReused(): void
    {
        $this->source(self::BYTES);
        $this->worker(fault: 'fail-3', exit: 10);
        $session = $this->session();
        unlink($session.'/1');
        $other = fopen($session.'/2', 'r+b');
        fwrite($other, 'wrong!!');
        fclose($other);
        $result = $this->worker('resume');
        self::assertSame(0, $result['metrics']['reusedBytes']);
        self::assertSame(2 * self::PART, $result['metrics']['retransmittedBytes']);
        self::assertSame([1, 2, 3, 1, 2, 3, 4], $this->partNumbers());
        $this->assertVerified($result, self::BYTES);
    }

    public function testAbsentUploadIsNeverRecreated(): void
    {
        $this->source(self::BYTES);
        $this->worker(fault: 'fail-2', exit: 10);
        $session = $this->session();
        rename($session, $session.'-aborted');
        self::assertSame('missing_upload', $this->worker('resume', exit: 10)['reason']);
        self::assertSame(1, $this->countOp('create'));
        self::assertSame(0, $this->countOp('complete'));
    }

    public function testSameLengthBadReadbackAndForeignCommitCannotSucceed(): void
    {
        $this->source(self::BYTES);
        $result = $this->worker(fault: 'corrupt', exit: 11);
        self::assertSame('conflict', $result['state']);
        self::assertNull($result['object']);
        self::assertSame(self::BYTES, filesize($this->object()));
        $bad = hash_file('sha256', $this->object());
        self::assertNotSame(hash_file('sha256', $this->root.'/input'), $bad);
        self::assertSame('conflict', $this->worker(exit: 11, job: 'foreign')['state']);
        self::assertSame($bad, hash_file('sha256', $this->object()));
        self::assertSame('conflict', $this->worker(fault: 'race-commit', exit: 11, job: 'race', key: 'other.bin')['state']);
        self::assertSame('winner', file_get_contents($this->object('other.bin')));
        self::assertSame(2, $this->countOp('complete'));
    }

    public function testCompetingProcessesAndKilledLockHolder(): void
    {
        $this->source(self::BYTES);
        $input = new InputStream();
        $first = new Process($this->command('upload', 'lock'), null, null, $input, 15);
        $first->start();
        try {
            self::assertTrue($first->waitUntil(static fn (string $type, string $text): bool => str_contains($text, 'locked')));
            self::assertSame('busy', $this->worker('resume', exit: 10)['reason']);
            $first->signal(9);
            $first->wait();
            self::assertSame(9, $first->getTermSignal());
        } finally {
            if ($first->isRunning()) {
                $first->stop(0);
            }
            $input->close();
        }
        $result = $this->worker('resume');
        $this->assertVerified($result, self::BYTES);
        self::assertSame(1, $result['metrics']['reusedParts']);
        self::assertSame([1, 2, 3, 4], $this->partNumbers());
    }

    /** @dataProvider pagination */
    public function testPaginationBeyondOneThousandAndMalformedPages(string $fault): void
    {
        $storage = $this->createMock(ObjectStorage::class);
        $target = new ObjectTarget('test-bucket', 'media/file.bin');
        $calls = [];
        $storage->method('listParts')->willReturnCallback(static function ($target, $id, $after) use (&$calls, $fault): PartPage {
            $calls[] = $after;
            $numbers = $after === null ? array_reverse(range(1, 1000)) : [1001];
            if ($fault === 'duplicate') {
                $numbers = [1000];
            }
            $parts = array_map(static fn ($n) => new StoredPart($n, 1, '"opaque"', str_repeat('a', 64)), $numbers);
            return new PartPage($parts, $after === null || $fault === 'loop' ? 1000 : null);
        });
        $transfer = new UploadTransfer($storage, new UploadOptions(), $target, $this->checkpoint());
        $list = new \ReflectionMethod($transfer, 'list');
        if (PHP_VERSION_ID < 80100) {
            $list->setAccessible(true);
        }
        if ($fault !== '') {
            $this->expectExceptionMessage('invalid_part_list');
        }
        $parts = $list->invoke($transfer, ['upload' => 'fixture-id', 'plan' => ['count' => 1001]]);
        self::assertSame([null, 1000], $calls);
        self::assertSame(range(1, 1001), array_keys($parts));
    }

    public static function pagination(): array { return [[''], ['duplicate'], ['loop']]; }

    public function testNoSdkAndBoundedPlan(): void
    {
        self::assertSame('new', $this->checkpoint()->status()->state());
        $this->source(1);
        unlink($this->root.'/input');
        symlink(__FILE__, $this->root.'/input');
        self::assertSame('invalid_source', $this->worker(exit: 10)['reason']);
        $options = new UploadOptions(1, self::PART, 0, 60000000000);
        foreach ([self::PART * 10000 + 1, 60000000001] as $size) {
            try {
                $options->plan($size);
                self::fail('Over-budget plan accepted.');
            } catch (UploadException $error) {
                self::assertSame('budget', $error->reason());
            }
        }
        $this->expectExceptionMessage(class_exists(\Aws\S3\S3Client::class) ? 'unsupported_s3_configuration' : 'missing_aws_sdk');
        new S3ObjectStorage(new \stdClass(), 'test', true);
    }

    public function testTrustedManifestMismatchIsRejectedBeforeNetwork(): void
    {
        $this->source(8);
        $checkpoint = $this->checkpoint();
        $uploader = new MultipartUploader(new FileObjectStorage($this->root.'/remote'));
        try {
            $uploader->upload($this->root.'/input', new ObjectTarget('test-bucket', 'media/file.bin'), $checkpoint,
                expectedSha256: str_repeat('0', 64));
            self::fail('Manifest mismatch accepted.');
        } catch (UploadException $error) {
            self::assertSame('source_digest_mismatch', $error->reason());
        }
        self::assertSame('new', $checkpoint->status()->state());
        self::assertFileDoesNotExist($this->root.'/remote/requests');
    }

    /** @dataProvider damagedState */
    public function testCheckpointRejectsBadMacAndValidlySignedBadSchema(string $damage): void
    {
        $this->source(self::BYTES);
        $this->worker(fault: 'fail-2', exit: 10);
        $path = $this->root.'/private/job.json';
        [$mac, $json] = explode("\n", file_get_contents($path), 2);
        $state = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        if ($damage === 'schema') {
            $state['schema'] = 'f25/unknown';
        } elseif ($damage === 'part') {
            $state['parts'][2] = $state['parts'][1];
            unset($state['parts'][1]);
            $state['parts'][0] = $state['parts'][2];
        }
        $json = json_encode($state);
        $key = str_repeat('f25-test-key-', 4);
        $bad = match ($damage) {
            'truncate' => substr($mac, 0, 19),
            'mac' => str_repeat('a', 64)."\n".$json,
            default => hash_hmac('sha256', "php-ffmpeg:f25/1\0job\0".$json, $key)."\n".$json,
        };
        file_put_contents($path, $bad);
        $this->expectExceptionMessage('invalid_checkpoint');
        $this->checkpoint()->status();
    }

    public static function damagedState(): array { return [['truncate'], ['mac'], ['schema'], ['part']]; }

    private function assertVerified(array $result, int $bytes): void
    {
        $hash = hash_file('sha256', $this->root.'/input');
        self::assertSame('verified', $result['state']);
        self::assertSame($bytes, $result['object']['bytes']);
        self::assertSame($hash, $result['object']['sha256']);
        self::assertSame($hash, hash_file('sha256', $this->object()));
        self::assertNotEmpty($result['object']['version']);
    }

    private function source(int $size): void
    {
        $output = fopen($this->root.'/input', 'wb');
        for ($offset = 0; $offset < $size; $offset += 65536) {
            fwrite($output, substr(str_repeat(hash('sha256', (string) $offset, true), 2048), 0, min(65536, $size - $offset)));
        }
        fclose($output);
    }

    private function checkpoint(): UploadCheckpoint
    {
        return new UploadCheckpoint($this->root.'/private', 'job', str_repeat('f25-test-key-', 4));
    }

    private function worker(string $mode = 'upload', string $fault = '', int $exit = 0, string $job = 'job',
        string $bucket = 'test-bucket', string $key = 'media/file.bin', string $scope = 'fixture', int $part = self::PART,
        int $threshold = 1, int $retries = 0): array
    {
        $process = new Process($this->command($mode, $fault, $job, $bucket, $key, $scope, $part, $threshold, $retries), null, null, null, 20);
        self::assertSame($exit, $process->run(), $process->getErrorOutput().$process->getOutput());
        return $process->getOutput() === '' ? [] : json_decode($process->getOutput(), true, 12, JSON_THROW_ON_ERROR);
    }

    private function command(string $mode, string $fault, string $job = 'job', string $bucket = 'test-bucket',
        string $key = 'media/file.bin', string $scope = 'fixture', int $part = self::PART, int $threshold = 1, int $retries = 0): array
    {
        return [PHP_BINARY, __DIR__.'/upload-worker.php', $this->root, $mode, $fault, $job, $bucket, $key, $scope,
            (string) $part, (string) $threshold, (string) $retries];
    }

    private function session(): string
    {
        [$session] = glob($this->root.'/remote/*', GLOB_ONLYDIR);
        return $session;
    }

    private function object(string $key = 'media/file.bin'): string
    {
        return (new FileObjectStorage($this->root.'/remote'))->object(new ObjectTarget('test-bucket', $key)).'/data';
    }

    private function requests(): array
    {
        return array_map(static fn ($line) => json_decode($line, true, 8, JSON_THROW_ON_ERROR),
            file($this->root.'/remote/requests', FILE_IGNORE_NEW_LINES));
    }

    private function countOp(string $op): int
    {
        return count(array_filter($this->requests(), static fn ($row) => $row[0] === $op));
    }

    private function partNumbers(): array
    {
        return array_values(array_map(static fn ($row) => $row[1], array_filter($this->requests(), static fn ($row) => $row[0] === 'part')));
    }
}
