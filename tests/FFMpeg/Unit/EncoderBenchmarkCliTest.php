<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\Benchmark\{BenchmarkHost, BenchmarkPlan, BenchmarkReport, BenchmarkSchedule};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class EncoderBenchmarkCliTest extends TestCase
{
    private const ENTRY = __DIR__.'/../../../experiments/f21/benchmark.php';

    public function testInvalidOptionsBeforeScheduling(): void
    {
        foreach (['libx264', 'h264_videotoolbox'] as $name) {
            $pair = ['--profile=device', '--encoders='.$name];
            foreach ([$pair, array_reverse($pair)] as $args) {
                $cli = $this->offline($args, 2);
                self::assertStringContainsString('--encoders', $cli->getErrorOutput());
                self::assertStringContainsString('--profile=device', $cli->getErrorOutput());
            }
        }
        foreach ([['--quick', '--matrix'], ['--no-quality', '--mode=quality', '--target=0.95', '--tolerance=0.01', '--rates=100000,200000'],
            ['--verify=missing', '--profile=device'], ['--sessions=0', '--sessions=1'], ['--sessions=false'],
            ['--format=bad'], ['--encoders=h264_videotoolbox', '--preset=fast'], ['--metric=bad']] as $args) {
            $this->offline($args, 2);
        }
    }

    private function offline(array $args, int $exit): Process
    {
        $cli = new Process([PHP_BINARY, self::ENTRY, ...$args], null, ['PATH' => '']);
        self::assertSame($exit, $cli->run(), $cli->getErrorOutput());
        if ($exit === 2) {
            self::assertSame('', $cli->getOutput());
            self::assertStringNotContainsString('scheduled', $cli->getErrorOutput());
        }
        return $cli;
    }

    public function testOfflinePlansRetainHardwareAndExplicitOverrides(): void
    {
        $device = array_keys(BenchmarkPlan::CODECS);
        foreach ([[['--profile=device'], $device, [1, 2]],
            [['--matrix', '--profile=device', '--sessions=4', '--repeat=3'], $device, [1, 2, 4]],
            [['--profile=device', '--concurrency=1', '--repeat=3'], $device, [1]],
            [['--profile=device', '--mode=rate', '--rates=100000,200000'], $device, [1, 2]],
            [['--profile=device', '--mode=quality', '--metric=ssim', '--target=0.95', '--tolerance=0.01', '--rates=100000,200000'], $device, [1, 2]],
            [['--encoders=libx264'], ['libx264'], [1, 2]],
            [['--encoders=h264_videotoolbox', '--sessions=0'], ['h264_videotoolbox'], [1, 2]],
            [['--concurrency=2', '--matrix', '--encoders=libx265', '--no-quality'], ['libx265'], [2]]] as [$args, $names, $widths]) {
            $rows = array_map(static fn ($line) => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
                explode("\n", trim($this->offline($args, 1)->getOutput())));
            $plan = $rows[0]['plan'];
            self::assertSame($names, $plan['encoders']);
            self::assertSame($widths, $plan['concurrency']);
            self::assertSame($names, array_values(array_unique(array_column($rows[0]['manifest'], 'encoder'))));
            self::assertSame(0, end($rows)['accepted']);
        }
    }

    public function testNoHardwareFallbackWhenUnavailableOrOutOfSessions(): void
    {
        $header = json_decode(file(__DIR__.'/fixtures/f21.jsonl')[0], true, 32, JSON_THROW_ON_ERROR);
        $name = 'h264_videotoolbox';
        $trials = $header['environment']['trials']['libx264'];
        $trials[10]['status'] = 'unsupported';
        $trials[10]['encoded'] = $trials[10]['readback'] = false;
        $trials[10]['parameters'] = null;
        foreach (['budget', 'unavailable'] as $reason) {
            $plan = (new BenchmarkPlan(['encoders' => [$name], 'sessions' => $reason === 'budget' ? 0 : 1,
                'seconds' => 1, 'concurrency' => [1], 'repeat' => 1, 'warmup' => 0]))->options();
            if ($reason === 'unavailable') {
                $trials[8]['status'] = 'failed';
                $trials[8]['stage'] = 'encode';
                $trials[8]['encoded'] = $trials[8]['readback'] = false;
                $trials[8]['parameters'] = null;
            }
            $header['environment']['trials'] = [$name => $trials];
            $header['plan'] = $plan;
            $header['manifest'] = BenchmarkSchedule::manifest($plan);
            $header['prepared'] = $header['probed'] = 0;
            $host = new BenchmarkHost($plan);
            try {
                $report = (new BenchmarkSchedule($header))->evaluate(null, $host);
                self::assertSame(1, $report->exitCode());
                $row = $report->jsonSerialize()[1];
                self::assertNull($row['raw']);
                self::assertSame($reason, $row['result']['reason']);
                self::assertSame(0, $report->summary()['accepted']);
            } finally {
                $host->close();
            }
        }
    }

    public function testLaunchExceptionsThroughScheduleAndReplay(): void
    {
        foreach ([['1,2,3', ['--concurrency=1,2', '--warmup=0'], 'observation', 0],
            ['1', ['--concurrency=1', '--warmup=1'], 'warmup', 1],
            ['1', ['--concurrency=1', '--warmup=0', '--mode=rate', '--rates=100000,200000'], 'calibration', 1],
            ['2', ['--concurrency=2', '--warmup=0'], 'observation', 1]] as [$fail, $args, $phase, $started]) {
            $cli = new Process([PHP_BINARY, '-d', 'auto_prepend_file='.__DIR__.'/fixtures/f21-launch.php', self::ENTRY,
                '--seconds=1', '--repeat=1', '--cpuSlots=4', '--no-quality', ...$args], null, ['F21_FAIL' => $fail]);
            self::assertSame(1, $cli->run(), $cli->getErrorOutput());
            self::assertStringNotContainsString('private-launch-diagnostic', $cli->getOutput().$cli->getErrorOutput());
            $file = tempnam(sys_get_temp_dir(), 'launch-');
            try {
                file_put_contents($file, $cli->getOutput());
                $report = BenchmarkReport::verify($file);
                self::assertSame(1, $report->exitCode());
                $this->offline(['--verify='.$file], 1);
                self::assertSame(0, $report->summary()['accepted']);
                $count = $failed = 0;
                foreach ($report as $row) {
                    if (!isset($row['raw'])) continue;
                    $result = $row['result'];
                    $count += $result['processesStarted'];
                    self::assertLessThanOrEqual($result['processesStarted'], $result['peak']);
                    foreach ($result['observations'] as $job) {
                        if ($job['reason'] === 'launch') {
                            self::assertSame($phase, $row['type']);
                            ++$failed;
                        }
                        if ($fail === '2' && $job['reason'] !== 'launch') self::assertSame('passed', $job['status']);
                    }
                }
                self::assertSame(count(explode(',', $fail)), $failed);
                self::assertSame($started, $count);
            } finally {
                unlink($file);
            }
        }
    }
}
