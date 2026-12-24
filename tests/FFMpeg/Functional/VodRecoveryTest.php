<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Format\Hls\Vod\{ClosedUnit, RecoveryJournal, ReleasePlan, SealedObjectSink, TranscodePlan, VodPackager, VodTranscoder};
use PHPUnit\Framework\TestCase;
use FFMpeg\Format\Hls\Vod\TranscodeCompiler;
use FFMpeg\Format\Hls\RunReport;
use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\KeyMaterial;
use Symfony\Component\Process\Process;

final class VodRecoveryTest extends TestCase
{
    private string $source;
    private array $objects = [];
    private array $records = [];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') self::markTestSkipped('POSIX pipes required.');
        $this->source = tempnam(sys_get_temp_dir(), 'recovery-');
        (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
            '-f', 'lavfi', '-i', 'sine=sample_rate=48000', '-t', '3.56', '-c:v', 'libx264', '-preset', 'ultrafast',
            '-c:a', 'aac', '-f', 'mp4', $this->source]))->mustRun();
    }

    protected function tearDown(): void
    {
        if (isset($this->source)) unlink($this->source);
    }

    private function plan(): TranscodePlan
    {
        return TranscodePlan::create('resume')->source($this->source)->segmentDuration(3.2)
            ->video('v', 'h264', 180, 400000)->audio('a', 1, 'en', true, channels: 1)->joinInit();
    }

    private function sink(): SealedObjectSink
    {
        return new class($this->objects) extends SealedObjectSink {
            private array $objects;
            public function __construct(array &$objects) { parent::__construct(8388608); $this->objects = &$objects; }
            protected function submit(string $objectId, $stream): array
            {
                if (isset($this->objects[$objectId])) throw new \LogicException('Duplicate delivery.');
                $bytes = $this->objects[$objectId] = stream_get_contents($stream);
                return ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
            }
            protected function discard(): void {}
        };
    }

    private function journal(bool $short = false, ?int $expected = null, bool $resume = false, bool $seek = false): RecoveryJournal
    {
        return new RecoveryJournal(hash_file('sha256', $this->source), $this->records, $expected ?? count($this->records),
            function ($json) { $this->records[] = $json; },
            fn ($id) => ['lengthBytes' => strlen($this->objects[$id]), 'sha256' => hash('sha256', $this->objects[$id])],
            fn ($id, $offset, $length) => substr($this->objects[$id], $offset, $length - (int) $short), resumeEncoding: $resume, seekVideo: $seek);
    }

    public function testRunReportSeparatesSettingsFromTimingAndPrivateFields(): void
    {
        $runner = new VodTranscoder();
        $settings = [];
        foreach ([150000, 150000, 170000] as $rate) {
            $this->objects = [];
            $plan = TranscodePlan::create('privateVersion')->source($this->source)->video('privateId', 'h264', 90, $rate)
                ->preferCopy('privateId')->joinInit();
            $report = new RunReport();
            $result = $runner->runExperimentalProtected($plan, $this->sink(), new KeyMaterial(str_repeat('K', 32)),
                ['title' => 'privateTitle'], 2, report: $report);
            $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            foreach (['private', $this->source, str_repeat('K', 32), 'meta.bin'] as $value) self::assertStringNotContainsString($value, $json);
            $data = $report->jsonSerialize();
            self::assertSame('success', $data['status']);
            self::assertSame(hash_file('sha256', $this->source), $data['sourceSha256']);
            self::assertSame(array_values($result['receipts']), $data['artifacts']['receipts']);
            self::assertSame('libx264', $data['settings']['tracks'][0]['encoder']);
            self::assertSame('video_format', $data['settings']['tracks'][0]['copyFallback']);
            self::assertArrayHasKey('ffmpeg', $data['tools']);
            self::assertArrayHasKey('ffprobe', $data['tools']);
            $settings[] = $data['settings'];
        }
        self::assertSame($settings[0], $settings[1]);
        $settings[1]['tracks'][0]['requested']['bitrate'] = 170000;
        self::assertSame($settings[1], $settings[2]);
    }

    public function testRunReportCompletedTracksAndFailure(): void
    {
        $runner = new VodTranscoder();
        $runner->run($this->plan(), $this->sink(), journal: $this->journal(), report: $first = new RunReport());
        self::assertTrue($first->jsonSerialize()['settings']['tracks'][0]['syncLookaheadDisabled']);
        $runner->run($this->plan(), $this->sink(), journal: $this->journal(resume: true), report: $last = new RunReport());
        self::assertSame(0, $last->jsonSerialize()['settings']['processes']);
        self::assertSame('completed', $last->jsonSerialize()['settings']['tracks'][0]['encoder']);
        $error = new \RuntimeException('privateFailure');
        $failure = new RunReport();
        try {
            $runner->run($this->plan(), $this->sink(), static fn () => throw $error, report: $failure);
            self::fail('Expected the original failure.');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame(['stage' => 'prepare', 'category' => 'runtime'], $failure->jsonSerialize()['failure']);
        self::assertStringNotContainsString('privateFailure', json_encode($failure, JSON_THROW_ON_ERROR));
        $this->expectException(\LogicException::class);
        $runner->run($this->plan(), $this->sink(), report: $failure);
    }

    public function testRecoveryPinsLookaheadAndRejectsMixedBindings(): void
    {
        $plan = TranscodePlan::create('resume')->source($this->source)->segmentDuration(1)->video('v', 'h264', 90, 150000)->joinInit();
        $runner = new VodTranscoder();
        $spec = $plan->definition();
        [$release, $jobs, $prefix] = (new TranscodeCompiler())->compile($spec, realpath($this->source),
            $runner->probe($this->source)['streams'], 2, true, 33554432);
        $binding = fn ($jobs) => hash('sha256', json_encode([hash_file('sha256', $this->source), $release->versionId(),
            $release->tracks(), $release->layout(), $release->joinInit(), $release->limit(),
            [true, true, 'clear', 1, [], [$spec, $prefix, $jobs, 'ffmpeg']]], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $old = $binding($jobs);
        array_push($jobs['v']['arguments'], '-x264-params', 'sync-lookahead=0');
        $runner->run($plan, $this->sink(), journal: $this->journal());
        $row = json_decode($this->records[0], true, 8, JSON_THROW_ON_ERROR);
        self::assertSame($binding($jobs), $row[1]);
        $row[1] = $old;
        $this->records[0] = json_encode($row, JSON_THROW_ON_ERROR);
        $mixed = $this->records;
        $this->records = [$mixed[0]];
        $this->objects = [$row[3] => $this->objects[$row[3]]];
        $runner->run($plan, $this->sink(), journal: $journal = $this->journal(resume: true));
        self::assertTrue($journal->usesLegacyEncoding());
        self::assertSame($old, json_decode($this->records[1], true, 8, JSON_THROW_ON_ERROR)[1]);
        $this->records = $mixed;
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid recovery binding');
        $runner->run($plan, $this->sink(), journal: $this->journal());
    }

    public function testVideoSeekPreservesFractionalFpsGrid(): void
    {
        (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
            '-t', '8.36', '-c:v', 'libx264', '-g', '25', '-f', 'mp4', $this->source]))->mustRun();
        foreach ([[true, false], [false, false], [true, true]] as [$shared, $isolated]) {
            $this->records = $this->objects = [];
            $plan = TranscodePlan::create('seek')->source($this->source)->frameRate(30000, 1001)
                ->segmentDuration(1)->video('v', 'h264', 180, 400000)->video('low', 'h264', 90, 150000)->joinInit();
            $runner = new VodTranscoder(sharedDecode: $shared, isolateHighest: $isolated);
            $runner->run($plan, $this->sink(), journal: $this->journal());
            $objects = $records = [];
            foreach ($this->records as $json) {
                $row = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
                if (!preg_match('~/(v/[0-5]|low/[0-3])\.m4s$~', $row[3])) continue;
                $objects[$row[3]] = $this->objects[$row[3]];
                $row[2] = count($records);
                $records[] = json_encode($row, JSON_THROW_ON_ERROR);
            }
            foreach ([false, true] as $seek) {
                $this->records = $records;
                $this->objects = $objects;
                $result = $runner->run($plan, $this->sink(), journal: $this->journal(resume: true, seek: $seek), report: $report = new RunReport());
                $tracks = $report->jsonSerialize()['settings']['tracks'];
                self::assertSame([6, 4], array_column($tracks, 'nextSequence'));
                self::assertSame($seek ? array_values($result['videoSeekSeconds']) : [null, null], array_column($tracks, 'seekSeconds'));
                ksort($result['receipts']);
                if (!$seek) $reference = $result['receipts'];
                else {
                    self::assertSame(['v' => $shared && !$isolated ? 3 : 5, 'low' => 3], $result['videoSeekSeconds']);
                    self::assertSame($reference, $result['receipts']);
                }
            }
        }
    }

    public function testVideoToolboxRestart(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin' || in_array(false, (new VodTranscoder())->probeVideoToolbox(), true)) {
            self::markTestSkipped('Both VideoToolbox codecs required.');
        }
        foreach (['videotoolbox', 'videotoolbox-pipeline', 'videotoolbox-lanczos'] as $backend) {
            foreach (['h264', 'hevc'] as $codec) {
                $this->records = $this->objects = [];
                $runner = new VodTranscoder(videoBackend: $backend);
                $plan = TranscodePlan::create('hw')->source($this->source)->segmentDuration(0.8)
                    ->video('v', $codec, 180, 400000)->joinInit();
                $first = $runner->run($plan, $this->sink(), journal: $this->journal());
                $this->records = array_slice($this->records, 0, 3);
                $this->objects = array_slice($this->objects, 0, 3, true);
                $progress = [];
                $last = $runner->run($plan, $this->sink(), progress: static function ($id, $n) use (&$progress) {
                    $progress[] = $n;
                }, journal: $this->journal(resume: true, seek: true));
                self::assertSame([3, 4], $progress);
                self::assertSame(['v' => 1], $last['videoSeekSeconds']);
                self::assertSame(array_column($first['index']->tracks()['v']['segments'], 'packetTicks'),
                    array_column($last['index']->tracks()['v']['segments'], 'packetTicks'));
                $decode = new Process(['ffmpeg', '-v', 'error', '-xerror', '-i', 'pipe:0', '-f', 'null', '-']);
                $decode->setInput(implode('', $this->objects));
                self::assertSame(0, $decode->run(), $decode->getErrorOutput());
            }
        }
    }

    public function testResumeSkipsCompletedTracksAndOnlyReportsNewFragments(): void
    {
        $plan = $this->plan()->segmentDuration(0.8)->video('second', 'h264', 90, 150000);
        $runner = new VodTranscoder();
        $first = $runner->run($plan, $this->sink(), journal: $this->journal());
        $this->records = array_values(array_filter($this->records, function ($json) {
            $id = json_decode($json, true, 8, JSON_THROW_ON_ERROR)[3];
            if (!preg_match('~/second/[2-4]\.m4s$~', $id)) return true;
            unset($this->objects[$id]);
            return false;
        }));
        foreach ($this->records as $i => $json) {
            $row = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            $row[2] = $i;
            $this->records[$i] = json_encode($row, JSON_THROW_ON_ERROR);
        }
        $progress = [];
        $result = $runner->run($plan, $this->sink(), progress: static function ($id, $sequence) use (&$progress) {
            $progress[] = [$id, $sequence];
        }, journal: $this->journal(resume: true));
        self::assertSame([['second', 2], ['second', 3], ['second', 4]], $progress);
        foreach ($first['index']->tracks() as $id => $track) {
            self::assertSame(array_column($track['segments'], 'durationTicks'), array_column($result['index']->tracks()[$id]['segments'], 'durationTicks'));
        }
        $again = $runner->run($plan, $this->sink(), journal: $this->journal(resume: true));
        self::assertSame(0, $again['encoderProcesses']);
        self::assertSame($result['index']->toJson(), $again['index']->toJson());
    }

    public function testFractionalRateAndOneFrameTail(): void
    {
        foreach ([[25, 1, 1.76, 'h264'], [30000, 1001, 1.0, 'hevc']] as [$num, $den, $seconds, $codec]) {
            $this->objects = $this->records = [];
            $plan = TranscodePlan::create('tail')->source($this->source)->frameRate($num, $den)->segmentDuration($seconds)
                ->video('v', $codec, 180, 400000)->joinInit();
            $runner = new VodTranscoder(sharedDecode: false);
            $first = $runner->run($plan, $this->sink(), journal: $this->journal());
            array_pop($this->objects);
            array_pop($this->records);
            $last = $runner->run($plan, $this->sink(), journal: $this->journal(resume: true));
            $segments = $last['index']->tracks()['v']['segments'];
            self::assertSame(array_column($first['index']->tracks()['v']['segments'], 'packetTicks'), array_column($segments, 'packetTicks'));
            if ($num === 25) self::assertSame(512, end($segments)['packetTicks']);
            $decode = new Process(['ffmpeg', '-v', 'error', '-xerror', '-i', 'pipe:0', '-f', 'null', '-']);
            $decode->setInput(implode('', $this->objects));
            self::assertSame(0, $decode->run(), $decode->getErrorOutput());
        }
    }

    public function testResampledAacAlignsWithContinuousDecodeAcrossRestart(): void
    {
        (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'anoisesrc=r=48000:seed=57:d=4',
            '-c:a', 'alac', '-f', 'mp4', $this->source]))->mustRun();
        $decode = function () {
            $process = new Process(['ffmpeg', '-v', 'error', '-xerror', '-i', 'pipe:0', '-f', 'f32le', 'pipe:1']);
            $process->setInput(implode('', $this->objects));
            return unpack('g*', $process->mustRun()->getOutput());
        };
        foreach ([48000, 44100] as $rate) {
            $this->objects = $this->records = [];
            $plan = TranscodePlan::create('audio')->source($this->source)->segmentDuration(0.8)
                ->audio('a', 0, 'en', true, sampleRate: $rate, channels: 1)->joinInit();
            $runner = new VodTranscoder();
            $reference = $runner->run($plan, $this->sink(), journal: $this->journal());
            $pcm = $decode();
            $this->objects = array_slice($this->objects, 0, 3, true);
            $this->records = array_slice($this->records, 0, 3);
            $result = $runner->run($plan, $this->sink(), journal: $this->journal(resume: true));
            $actual = $decode();
            self::assertCount(count($pcm), $actual);
            $track = $result['index']->tracks()['a'];
            self::assertSame($reference['index']->tracks()['a']['durationTicks'], $track['durationTicks']);
            $boundary = $track['segments'][3]['startTicks'];
            foreach ([-4096, 0, 4096] as $delta) {
                $start = $boundary + $delta;
                $errors = [];
                foreach ([-1024, -1, 0, 1, 1024] as $shift) {
                    $errors[$shift] = 0;
                    for ($i = $start; $i < $start + 4096; ++$i) $errors[$shift] += ($pcm[$i] - $actual[$i + $shift]) ** 2;
                }
                self::assertSame(0, array_search(min($errors), $errors, true));
                self::assertLessThan($errors[1] / 2, $errors[0]);
            }
        }
    }

    public function testContinueFromClosedUnitsWithoutReplayingProducer(): void
    {
        $reference = (new VodTranscoder())->run($this->plan(), $this->sink());
        $bytes = $this->objects;
        $this->objects = [];
        $tracks = $reference['index']->tracks();
        $spec = [];
        foreach ($tracks as $id => $track) {
            $spec[$id] = array_intersect_key($track, array_flip(['codec', 'timescale', 'bandwidth', 'resolution', 'name', 'language', 'default', 'channels']));
        }
        $plan = new ReleasePlan('resume', $spec, 'separate', true);
        $packager = new VodPackager(nativeTiming: true);
        $session = $packager->openClear($plan, $this->sink(), $this->journal());
        $path = tempnam(sys_get_temp_dir(), 'unit-');
        $unit = static function ($range) use ($path, $bytes) {
            $data = substr($bytes[$range['objectId']], $range['offsetBytes'], $range['lengthBytes']);
            return new ClosedUnit($path, file_put_contents($path, $data));
        };
        try {
            foreach ($tracks as $id => $track) {
                $session->pushInit($id, $unit($track['init']));
                $first = $track['segments'][0];
                $session->pushSegment($id, 0, $unit($first), 0, $first['packetTicks']);
            }
            $session->abort();
            self::assertCount(2, $this->records);
            $session = $packager->openClear($plan, $this->sink(), $this->journal());
            foreach ($tracks as $id => $track) {
                $tail = $track['segments'][1];
                self::assertSame(['needsInit' => false, 'nextSequence' => 1, 'packetTicks' => $tail['startTicks']], $session->cursor($id));
                $session->pushSegment($id, 1, $unit($tail), $tail['startTicks'], $tail['packetTicks']);
                $session->finishTrack($id, array_column($track['segments'], 'playlistTicks'), $track['durationTicks'],
                    $track['primingSamples'] ?? 0, $track['trimSource'] ?? null);
            }
            $result = $session->finish(0, true);
            self::assertSame($tracks, $result['index']->tracks());
            self::assertEquals($reference['receipts'], $result['receipts']);
        } finally {
            unlink($path);
        }
    }

    public function testAllLayoutsAndRepeatedRecovery(): void
    {
        foreach ([$this->plan()->joinInit(false), $this->plan()->singleFile(), $this->plan()->groupBySegments(3),
            $this->plan()->groupByBytes(10000)] as $plan) {
            $this->records = $this->objects = [];
            $first = (new VodTranscoder())->run($plan, $this->sink(), journal: $this->journal());
            $records = $this->records;
            $second = (new VodTranscoder())->run($plan, $this->sink(), journal: $this->journal());
            self::assertSame($records, $this->records);
            self::assertSame($first['receipts'], $second['receipts']);
            self::assertSame($first['index']->toJson(), $second['index']->toJson());
        }
    }

    public function testReplayRejectsDifferentPayloadEvenWithMatchingStoredReceipt(): void
    {
        $runner = new VodTranscoder();
        $runner->run($this->plan(), $this->sink(), journal: $this->journal());
        // Keep the container and timing intact, changing only the last byte of a clear sample.
        $i = array_key_last($this->records);
        $row = json_decode($this->records[$i], true, 8, JSON_THROW_ON_ERROR);
        $bytes = &$this->objects[$row[3]];
        $bytes[-1] = chr(ord($bytes[-1]) ^ 1);
        $row[4]['sha256'] = hash('sha256', $bytes);
        $this->records[$i] = json_encode($row, JSON_THROW_ON_ERROR);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Replayed encoder prefix differs from checkpoint.');
        $runner->run($this->plan(), $this->sink(), journal: $this->journal());
    }

    public function testRejectChangedInputsAndInvalidRecords(): void
    {
        $runner = new VodTranscoder();
        $runner->run($this->plan(), $this->sink(), journal: $this->journal());
        $original = $this->records;
        $id = array_key_first($this->objects);
        foreach (['short', 'order', 'duplicate', 'truncated', 'plan', 'receipt', 'source'] as $case) {
            $plan = $this->plan();
            $this->records = $original;
            if ($case === 'order') $this->records = array_reverse($original);
            if ($case === 'duplicate') $this->records[] = $original[0];
            if ($case === 'truncated') array_pop($this->records);
            if ($case === 'plan') $plan->groupBySegments(2);
            $journal = $this->journal($case === 'short', count($original));
            if ($case === 'receipt') $this->objects[$id][0] = "x";
            if ($case === 'source') file_put_contents($this->source, "\0", FILE_APPEND);
            try {
                $runner->run($plan, $this->sink(), journal: $journal);
                self::fail("Accepted $case.");
            } catch (\UnexpectedValueException $error) {
                self::assertMatchesRegularExpression('/checkpoint|recovery/i', $error->getMessage());
            }
        }
    }
}
