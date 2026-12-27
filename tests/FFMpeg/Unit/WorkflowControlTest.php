<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\Format\Hls\Workflow\WorkflowControl;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class WorkflowControlTest extends TestCase
{
    private function attach(WorkflowControl $control): void
    {
        $control->start();
        $state = ['identity' => ['tracks' => [['a', 100, 100], ['b', 200, 100]]],
            'stage' => 'verify', 'status' => 'running', 'revision' => 1, 'reused' => []];
        $control->bind($state, 10);
        $state['stage'] = 'restore:a';
        $control->event($state);
    }

    public function testPreAdmissionControl(): void
    {
        foreach (['cancel', 'timeout', 'signal_failed', 'during'] as $case) {
            $polls = 0;
            $control = new WorkflowControl(signal: static function () use ($case, &$polls) {
                if ($case === 'signal_failed') throw new \RuntimeException('private');
                return $case === 'during' && ++$polls >= 3 ? 'cancel' : null;
            }, timeout: $case === 'timeout' ? 0.001 : null);
            $control->start();
            if ($case === 'cancel') $control->cancel();
            if ($case === 'timeout') usleep(5000);
            $child = new Process([PHP_BINARY, '-r', $case === 'during' ? 'usleep(300000);' : 'exit(0);']);
            try {
                $control->run($child);
                self::fail('Unexpected launch or completion: '.$case);
            } catch (\RuntimeException $error) {
                self::assertSame($case === 'during' ? 'cancel' : $case, $control->reason());
                self::assertSame($case === 'during', $child->isStarted());
                self::assertFalse($child->isRunning());
                if ($case === 'during') self::assertNotNull($child->getExitCode());
            }
        }
    }

    public function testFragmentedProgressAndObserverIsolation(): void
    {
        $events = [];
        $control = new WorkflowControl(static function ($event) use (&$events) {
            $events[] = $event;
            if (count($events) === 4) throw new \LogicException('do not emit this');
        });
        $this->attach($control);
        $control->progress("out_time_us=N/A\nwrong=42\nout_t", 10);
        $control->progress("ime_us=3000000\r\nout_time_us=1\nout_time_us=3000000\nout_time_us=6000000\n", 10);
        $control->progress("out_time_us=8000000\n", 10);
        self::assertSame([0.0, 0.0, 10.0, 20.0], array_column($events, 'percent'));
        self::assertNull($events[2]['etaSeconds']);
        self::assertNull($control->outcome());
    }

    public function testGlobalDeadlineReapsSilentChild(): void
    {
        $control = new WorkflowControl(timeout: 0.15);
        $this->attach($control);
        $process = new Process([PHP_BINARY, '-r', 'sleep(15);']);
        try {
            $control->run($process);
            self::fail('Expected timeout');
        } catch (\RuntimeException $error) {
            self::assertSame('timed_out', $control->outcome());
            self::assertSame('timeout', $control->reason());
            self::assertFalse($process->isRunning());
            self::assertNotNull($process->getExitCode());
        }
    }

    public function testSignalFailureStopsBeforeLaunch(): void
    {
        $control = new WorkflowControl(signal: static function () { throw new \Exception('private'); });
        $this->attach($control);
        $process = new Process([PHP_BINARY, '-v']);
        try {
            $control->run($process);
            self::fail('Expected signal failure');
        } catch (\RuntimeException $error) {
            self::assertSame('signal_failed', $control->reason());
            self::assertFalse($process->isStarted());
            self::assertStringNotContainsString('private', $error->getMessage());
        }
    }
}
