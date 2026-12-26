<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\Benchmark\{Admission, BatchEvidence, BenchmarkHost, BenchmarkPlan, BenchmarkReport, BenchmarkStatistics,
    EncodeBatch, EncoderBenchmark, QualityEvidence, ResourceSampler};
use PHPUnit\Framework\TestCase;

final class EncoderBenchmarkTest extends TestCase
{
    private const FILE = __DIR__.'/fixtures/f21.jsonl';

    private static function fixture(): array
    {
        return array_map(static fn ($line) => json_decode($line, true, 32, JSON_THROW_ON_ERROR), file(self::FILE));
    }

    public function testLaunchEvidence(): void
    {
        $task = ['start' => 2, 'queueNs' => 1, 'lastLive' => 2, 'end' => 3, 'error' => 'launch'];
        $batch = ['queued' => 1, 'tasks' => ['job' => $task], 'samples' => [], 'closed' => 4, 'stop' => null];
        $reader = new BatchEvidence(['deadline' => 10, 'timeout' => 5], '', []);
        $result = $reader->analyze($batch, ['job'], [], 0, 5);
        self::assertSame(0, $result['processesStarted']);
        self::assertSame(0, $result['spanNs']);
        self::assertSame(0, $result['peak']);
        self::assertNull($result['effectiveWidth']);
        self::assertSame('failed', $result['status']);
        foreach ([['exit' => 0], ['media' => []], ['usage' => null], ['quality' => []], ['lastLive' => 3],
            ['queueNs' => '1'], ['end' => 1], ['start' => null], ['unexpected' => 1]] as $change) {
            $batch['tasks']['job'] = $change + $task;
            $this->rejectLaunch($reader, $batch);
        }
        foreach (array_keys($task) as $key) {
            $batch['tasks']['job'] = $task;
            unset($batch['tasks']['job'][$key]);
            $this->rejectLaunch($reader, $batch);
        }
        $batch['tasks']['job'] = $task;
        $batch['samples'][] = ['at' => 2, 'rss' => ['job' => 1]];
        $this->rejectLaunch($reader, $batch);
    }

    private function rejectLaunch(BatchEvidence $reader, array $batch): void
    {
        try {
            $reader->analyze($batch, ['job'], [], 0, 5);
            self::fail('Invalid launch accepted');
        } catch (\UnexpectedValueException $e) {
            self::assertNotEmpty($e->getMessage());
        }
    }

    public function testTrialOrderPreservesDiagnostics(): void
    {
        $inventory = ['libx264' => [8 => ['status' => 'passed']], 'libx265' => [8 => ['status' => 'failed']]];
        self::assertSame(array_reverse($inventory, true), BenchmarkHost::orderedTrials(['libx265', 'libx264'], $inventory));
        $this->expectException(\UnexpectedValueException::class);
        BenchmarkHost::orderedTrials(['hevc_videotoolbox'], $inventory);
    }

    public function testPlanLimitsAndSourcePrivacy(): void
    {
        $plan = new BenchmarkPlan(['source' => __FILE__, 'concurrency' => [1, 2, 4]]);
        self::assertSame(realpath(__FILE__), $plan->source());
        self::assertArrayNotHasKey('source', $plan->options());
        self::assertSame(28, BenchmarkPlan::jobs($plan->options()));
        foreach ([['concurrency' => []], ['concurrency' => [1, 1]], ['concurrency' => [3]], ['repeat' => 0],
            ['warmup' => -1], ['repeat' => PHP_INT_MAX], ['threads' => 0], ['threads' => '2'], ['encoders' => ['shell']],
            ['encoders' => array_keys(BenchmarkPlan::CODECS), 'concurrency' => [1, 2, 4], 'repeat' => 10, 'warmup' => 2,
                'mode' => 'rate', 'rates' => [100000, 200000, 300000, 400000, 500000, 600000]],
            ['rates' => [200000]], ['mode' => 'rate', 'rates' => [100000, 100000]], ['metric' => 'vmaf', 'mode' => 'quality'],
            ['seconds' => 61], ['height' => 4320], ['target' => NAN], ['sessions' => 5], ['diskMiB' => 16385],
            ['source' => __DIR__.'/not-here'], ['source' => 'https://example.invalid'], ['presets' => ['libx264' => '-i']]] as $bad) {
            try {
                new BenchmarkPlan($bad);
                self::fail('Invalid plan accepted.');
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testPopulationAndMissingValues(): void
    {
        $s = BenchmarkStatistics::describe([4, 1, 3, null, 2]);
        self::assertSame(2.5, $s['median']);
        self::assertSame(2.5, $s['mean']);
        self::assertSame(2, $s['p50']);
        self::assertSame(4, $s['p95']);
        self::assertSame(1, $s['missing']);
        self::assertSame(sqrt(1.25), $s['sd']);
        self::assertSame(sqrt(1.25) / 2.5, $s['cv']);
        self::assertNull(BenchmarkStatistics::describe([0, 0])['cv']);
        self::assertNull(BenchmarkStatistics::describe([null])['mean']);
        self::assertEquals(0, BenchmarkStatistics::describe([7])['sd']);
        self::assertEquals(0, BenchmarkStatistics::describe([7, 7])['cv']);
    }

    public function testLeaseRollbackAndHardwareIsolation(): void
    {
        $p = (new BenchmarkPlan(['cpuSlots' => 2]))->options();
        $budget = new Admission($p, self::fixture()[0]['environment'], 10);
        self::assertFalse($budget->acquire('libx264', ['a', 'b']));
        self::assertTrue($budget->acquire('libx264', ['a']));
        $budget->release();
        self::assertTrue($budget->acquire('libx264', ['b']));
        $budget->release();
        $encoder = 'h264_videotoolbox';
        self::assertFalse($budget->acquire($encoder, ['a', 'b']));
        $args = EncodeBatch::settings($p, $encoder, 2500000, 1048576)['args'];
        self::assertSame('0', $args[array_search('-allow_sw', $args, true) + 1]);
        self::assertNotContains('libx264', $args);
    }

    public function testCliReplaysWithoutMediaToolsAndRejectsConflictingOptions(): void
    {
        $entry = dirname(__DIR__, 3).'/experiments/f21/benchmark.php';
        $verify = '--verify='.self::FILE;
        $cli = new \Symfony\Component\Process\Process([PHP_BINARY, $entry, $verify, '--format=json'], null, ['PATH' => '']);
        self::assertSame(0, $cli->run());
        $summary = json_decode($cli->getOutput(), true, 32, JSON_THROW_ON_ERROR)['summary'];
        self::assertSame(BenchmarkReport::verify(self::FILE)->summary(), $summary);
        foreach ([[$verify, '--quick'], ['--repeat=2', '--repeat=1'], ['--mode=quality', '--no-quality'], ['--concurrency=3']] as $args) {
            $invalid = new \Symfony\Component\Process\Process([PHP_BINARY, $entry, ...$args], null, ['PATH' => '']);
            self::assertSame(2, $invalid->run());
            self::assertSame('', $invalid->getOutput());
        }
    }

    public function testOfflineReplayExcludesWarmups(): void
    {
        $rows = iterator_to_array(BenchmarkReport::verify(self::FILE));
        self::assertSame('warmup', $rows[1]['type']);
        self::assertSame(1, $rows[3]['stats']['tasks']);
        self::assertSame($rows[2]['result']['aggregateFps'], $rows[3]['stats']['weightedFps']);
        self::assertSame(0, $rows[4]['exitCode']);
    }

    public static function contradictions(): iterable
    {
        yield 'trial bytes' => [0, 'environment.trials.libx264.8.bytes', 0];
        yield 'trial readback' => [0, 'environment.trials.libx264.8.readback', false];
        yield 'trial device' => [0, 'environment.trials.libx264.8.deviceSelection', 'other'];
        yield 'contradictory inspection' => [2, 'raw.tasks.@.error', 'inspection'];
        yield 'nonzero successful exit' => [2, 'raw.tasks.@.exit', 7];
        yield 'schema' => [0, 'schema', 'f21/2'];
        yield 'source' => [0, 'sample.sha256', str_repeat('a', 64)];
        yield 'backend' => [2, 'settings.backend', 'videotoolbox'];
        yield 'configuration' => [2, 'settings.rate', 100];
        yield 'duplicate' => [2, 'batchId', 'libx264-1-warmup-1'];
        yield 'media color' => [2, 'raw.tasks.@.media.stream.color_range', 'pc'];
        yield 'frames' => [2, 'raw.tasks.@.media.packets', 24];
        yield 'time' => [2, 'raw.tasks.@.end', 0];
        yield 'queue' => [2, 'raw.tasks.@.queueNs', 1];
        yield 'negative usage' => [2, 'raw.tasks.@.usage.userSeconds', -1];
        yield 'zero missing' => [2, 'raw.tasks.@.usage.deviceSessions', 0];
        yield 'segments' => [2, 'raw.tasks.@.quality.segments', []];
        yield 'mean' => [2, 'raw.tasks.@.quality.overall.ssim.mean', 0.1];
        yield 'model' => [2, 'raw.tasks.@.quality.vmaf.model', 'vmaf_other'];
        yield 'color' => [2, 'raw.tasks.@.quality.format.color_space', 'bt2020nc'];
        yield 'timeline' => [2, 'raw.tasks.@.quality.startUs', 1];
        yield 'fps' => [2, 'result.observations.@.fps', 999];
        yield 'speed' => [2, 'result.observations.@.speed', 999];
        yield 'rate' => [2, 'result.observations.@.payloadBps', 999];
        yield 'fallback' => [2, 'result.observations.@.actualBackend', 'videotoolbox'];
        yield 'throughput' => [2, 'result.aggregateFps', 999];
        yield 'overlap' => [2, 'result.peak', 2];
        yield 'statistics' => [3, 'stats.tasks', 2];
        yield 'exit' => [4, 'exitCode', 1];
        yield 'accepted' => [4, 'accepted', 4];
    }

    /** @dataProvider contradictions */
    public function testRejectsTamperingEvenWithNewDigest(int $index, string $path, mixed $value): void
    {
        $rows = self::fixture();
        $field = &$rows[$index];
        foreach (explode('.', $path) as $part) {
            $key = $part === '@' ? $rows[2]['ids'][0] : $part;
            self::assertArrayHasKey($key, $field);
            $field = &$field[$key];
        }
        $field = $value;
        $prefix = implode('', array_map([BenchmarkReport::class, 'line'], array_slice($rows, 0, 4)));
        $rows[4]['sha256'] = hash('sha256', $prefix);
        $this->invalid($prefix.BenchmarkReport::line($rows[4]));
    }

    private function invalid(string $text): void
    {
        $file = tempnam(sys_get_temp_dir(), 'f21-test-');
        try {
            file_put_contents($file, $text);
            BenchmarkReport::verify($file);
            self::fail('Invalid evidence accepted.');
        } catch (\UnexpectedValueException $e) {
            self::assertNotSame('', $e->getMessage());
        } finally {
            unlink($file);
        }
    }

    public function testTruncationAndInventory(): void
    {
        $lines = file(self::FILE);
        foreach (['', substr(implode('', $lines), 0, -1), implode('', array_slice($lines, 0, 4)),
            implode('', array_slice($lines, 1)), $lines[0].$lines[1].$lines[3].$lines[4], implode('', $lines).$lines[4],
            $lines[0].$lines[1].$lines[1].$lines[2].$lines[3].$lines[4], str_repeat(' ', 1048577)] as $text) $this->invalid($text);
    }

    public function testRateAndQualityBoundaries(): void
    {
        $p = ['mode' => 'rate', 'bitrate' => 1000000];
        foreach ([950000, 1050000] as $bps) self::assertNull(QualityEvidence::matchTarget($p, ['payloadBps' => $bps]));
        self::assertSame('rate_unmatched', QualityEvidence::matchTarget($p, ['payloadBps' => 949999]));
        $q = ['mode' => 'quality', 'metric' => 'vmaf', 'target' => 95, 'tolerance' => 1];
        self::assertSame('metric_unavailable', QualityEvidence::matchTarget($q, ['vmaf' => null, 'ssim' => 1]));
        self::assertNull(QualityEvidence::matchTarget($q, ['vmaf' => 94]));
        self::assertSame('quality_unmatched', QualityEvidence::matchTarget($q, ['vmaf' => 97]));
        self::assertSame('quality_unmatched', QualityEvidence::matchTarget(array_replace($q, ['metric' => 'psnrDb']), ['psnrDb' => 'inf']));
    }

    public function testRealChildOverlapAndCancellation(): void
    {
        $p = (new BenchmarkPlan())->options();
        $host = new BenchmarkHost($p);
        try {
            $settings = ['args' => [PHP_BINARY, '-r', 'usleep(200000);', 'ref.mp4', 'output.mp4']];
            $batch = (new EncodeBatch($host, $p))->execute($settings, ['a', 'b'], $host->now());
            self::assertSame([0, 0], array_values(array_column($batch['tasks'], 'exit')));
            self::assertGreaterThan(max(array_column($batch['tasks'], 'start')), min(array_column($batch['tasks'], 'lastLive')));
            self::assertNotSame($host->path('a'), $host->path('b'));
            $settings['args'][2] = 'exit(17);';
            $failed = (new EncodeBatch($host, $p))->execute($settings, ['c'], $host->now());
            self::assertSame('encode', $failed['tasks']['c']['error']);
        } finally {
            $host->close();
        }
        self::assertDirectoryDoesNotExist(dirname($host->path('a')));
        $report = (new EncoderBenchmark())->run(new BenchmarkPlan(), static fn () => true);
        self::assertSame('cancelled', $report->summary()['stop']);
        self::assertSame(1, $report->exitCode());
        foreach ($report as $row) if (isset($row['phase'])) self::assertNull($row['raw']);
    }

    public function testTimeoutDeadlineAndActiveCancellation(): void
    {
        foreach (['timeout', 'deadline', 'cancelled'] as $reason) {
            $p = (new BenchmarkPlan(in_array($reason, ['deadline', 'timeout'], true) ? [$reason => 1] : []))->options();
            $calls = 0;
            $host = new BenchmarkHost($p, static function () use (&$calls, $reason) { return $reason === 'cancelled' && ++$calls > 1; });
            try {
                $settings = ['args' => [PHP_BINARY, '-r', 'sleep(10);', 'ref.mp4', 'output.mp4']];
                $batch = (new EncodeBatch($host, $p))->execute($settings, ['a', 'b'], $host->now());
                self::assertSame($reason, $batch['tasks']['a']['error']);
                if ($reason === 'cancelled') self::assertArrayNotHasKey('b', $batch['tasks']);
                self::assertLessThan(5000000000, $host->now());
            } finally {
                $host->close();
            }
        }
    }
}
