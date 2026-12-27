<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Format\Hls\RunReport;
use FFMpeg\Format\Hls\Workflow\{HlsOutput, Rendition, WorkflowPlan, WorkflowRunner, WorkflowControl, WorkflowCheckpoint, WorkflowStepInterface};
use FFMpeg\Format\Hls\Workflow\Value\{ContainerPath, InputId, RenditionId};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class WorkflowRunReportTest extends TestCase
{
    public function testAdmissionAndInitialVerifyReport(): void
    {
        $root = sys_get_temp_dir().'/f24-report-'.bin2hex(random_bytes(10));
        mkdir($root, 0700);
        mkdir($root.'/private', 0700);
        try {
            (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
                '-t', '2', '-c:v', 'libx264', '-movflags', '+faststart', $root.'/input.mp4']))->mustRun();
            $plan = WorkflowPlan::create()->input(InputId::named('source'), ContainerPath::from($root.'/input.mp4'))
                ->output(HlsOutput::create(ContainerPath::from($root.'/published'))
                    ->rendition(Rendition::create(RenditionId::named('low'), 320, 180, 300000))
                    ->rendition(Rendition::create(RenditionId::named('high'), 640, 360, 750000)));
            $job = new WorkflowCheckpoint($root.'/private', 'demo', $key = bin2hex(random_bytes(32)));
            $runner = new WorkflowRunner();
            $fresh = new RunReport();
            $stop = new WorkflowControl();
            $stop->cancel();
            try {
                $runner->executeResumable($plan, $job, false, $fresh, $stop);
                self::fail('Pre-cancel ignored');
            } catch (\RuntimeException $error) {
                self::assertSame('cancelled', $stop->outcome());
                self::assertNull($job->status());
                self::assertSame(['schema' => 1, 'status' => 'pending'], $fresh->jsonSerialize());
                self::assertSame([], glob($root.'/private/*'));
            }
            $bare = new WorkflowCheckpoint($root.'/private', 'without-report', random_bytes(32));
            $bareEvents = [];
            $bareControl = new WorkflowControl(static function ($event) use (&$bareEvents, &$bareControl) {
                $bareEvents[] = $event;
                $bareControl->cancel();
            });
            try {
                $runner->executeResumable($plan, $bare, false, null, $bareControl);
                self::fail('Expected cancellation without a report');
            } catch (\RuntimeException $error) {
                self::assertSame('cancelled', $bare->status()['status']);
                self::assertSame(['running', 'cancelled'], array_column($bareEvents, 'status'));
                self::assertDirectoryDoesNotExist($root.'/published');
            }
            $bare->abandon();
            self::assertSame('cancelled', $bare->status()['status']);
            self::assertSame('cancel', $bare->status()['reason']);
            self::assertSame('abandon', $bare->status()['disposal']);
            foreach (['pause' => 'paused', 'cancel' => 'cancelled', 'timeout' => 'timed_out', 'signal_failed' => 'failed'] as $reason => $expected) {
                $report = new RunReport();
                $events = [];
                $active = false;
                $observer = static function ($event) use (&$events, &$active, &$control, $reason, $report) {
                    $events[] = $event + ['reportStatus' => $report->jsonSerialize()['status']];
                    if ($event['status'] !== 'running') return;
                    $active = true;
                    if ($reason === 'pause') $control->pause();
                    if ($reason === 'cancel') $control->cancel();
                    if ($reason === 'timeout') usleep(1200000);
                };
                $signal = static function () use (&$active, $reason) {
                    if ($active && $reason === 'signal_failed') throw new \RuntimeException('sensitive-signal');
                    return null;
                };
                $control = new WorkflowControl($observer, $signal, $reason === 'timeout' ? 1.0 : null);
                try {
                    $runner->executeResumable($plan, $job, $reason !== 'pause', $report, $control);
                    self::fail('Stop ignored');
                } catch (\RuntimeException $error) {
                    self::assertSame('Resumable workflow failed; inspect checkpoint status.', $error->getMessage());
                    self::assertNull($error->getPrevious());
                }
                $state = $job->status();
                self::assertSame($reason, $control->reason());
                self::assertSame(['running', $expected], array_column($events, 'status'));
                self::assertSame(['verify', 'verify'], array_column($events, 'stage'));
                self::assertSame('running', $events[0]['reportStatus']);
                self::assertSame([1, 2], array_column($events, 'sequence'));
                foreach (['revision', 'reason', 'run', 'attempt', 'status'] as $field) {
                    self::assertSame($state[$field], $events[1][$field]);
                }
                self::assertSame(0.0, $events[1]['percent']);
                self::assertNull($events[1]['etaSeconds']);
                self::assertSame('failed', $report->jsonSerialize()['status']);
                self::assertSame(['stage' => 'prepare', 'category' => 'runtime'], $report->jsonSerialize()['failure']);
                self::assertStringNotContainsString('sensitive-signal', json_encode($report));
                self::assertStringNotContainsString($root, json_encode($report));
                self::assertDirectoryDoesNotExist($root.'/published');
                $previous = $report->jsonSerialize();
                try {
                    $runner->executeResumable($plan, $job, true, $report, new WorkflowControl());
                    self::fail('Reused report');
                } catch (\LogicException $error) {
                    self::assertSame($previous, $report->jsonSerialize());
                    self::assertSame($state, $job->status());
                }
            }
            $events = [];
            $listener = static function ($event) use (&$events, &$control) {
                $events[] = $event;
                if ($event['stage'] === 'validated:low') $control->pause();
            };
            $control = new WorkflowControl($listener);
            try {
                $runner->executeResumable($plan, $job, true, $fresh, $control);
                self::fail('Expected a rendition pause');
            } catch (\RuntimeException $error) {
                self::assertSame('paused', $job->status()['status']);
                self::assertSame('failed', $fresh->jsonSerialize()['status']);
                self::assertSame('encode', $fresh->jsonSerialize()['failure']['stage']);
                self::assertSame(20.0, end($events)['percent']);
                self::assertNull(end($events)['etaSeconds']);
                self::assertSame(['paused'], array_values(array_diff(array_column($events, 'status'), ['running'])));
                self::assertDirectoryDoesNotExist($root.'/published');
            }
            $entry = dirname(__DIR__, 3).'/experiments/f24/recovery.php';
            $child = new Process([PHP_BINARY, $entry, $root, 'resume'], null, ['F24_KEY' => $key, 'F24_EVENTS' => 'yes']);
            $child->mustRun();
            $result = json_decode($child->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            self::assertSame(['low'], $result['reused']);
            self::assertSame('success', $result['report']['status']);
            self::assertSame('completed', $job->status()['status']);
            self::assertStringNotContainsString('encode:low', $child->getErrorOutput());
            self::assertSame('failed', $fresh->jsonSerialize()['status']);
            $completed = $job->status();
            $unused = new RunReport();
            try {
                $runner->executeResumable($plan, $job, true, $unused, new WorkflowControl());
                self::fail('Completed job replayed');
            } catch (\RuntimeException $error) {
                self::assertSame(['schema' => 1, 'status' => 'pending'], $unused->jsonSerialize());
                self::assertSame($completed, $job->status());
            }
        } finally {
            $files = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
            foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }

    public function testWorkflowSnapshotExcludesCustomStepsAndPaths(): void
    {
        if (PHP_OS_FAMILY === 'Windows') self::markTestSkipped('Container paths required.');
        $input = tempnam(sys_get_temp_dir(), 'privateSource');
        $directory = $input . '-out';
        try {
            (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
                '-t', '1', '-c:v', 'libx264', '-f', 'mp4', $input]))->mustRun();
            $plan = WorkflowPlan::create()->input(InputId::named('privateInput'), ContainerPath::from($input))
                ->step(new class implements WorkflowStepInterface {
                    public function videoFilter(): ?string { return 'null@privateFilter'; }
                    public function audioFilter(): ?string { return null; }
                    public function trim(): ?array { return null; }
                })->output(HlsOutput::create(ContainerPath::from($directory))
                    ->rendition(Rendition::create(RenditionId::named('privateTrack'), 320, 180, 200000)));
            $result = (new WorkflowRunner())->execute($plan, $report = new RunReport());
            self::assertSame($report->jsonSerialize(), $result->runReport());
            self::assertSame(hash_file('sha256', $input), $result->runReport()['sourceSha256']);
            self::assertSame(['custom'], $result->runReport()['settings']['steps']);
            self::assertSame(count($result->artifacts()), $result->runReport()['artifacts']['fileCount']);
            self::assertStringNotContainsString('private', json_encode($report, JSON_THROW_ON_ERROR));
        } finally {
            unlink($input);
            if (is_dir($directory)) {
                $files = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS);
                foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($directory);
            }
        }
    }
}
