<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Format\Hls\Workflow\{HlsOutput, Rendition, WorkflowCheckpoint, WorkflowControl, WorkflowPlan, WorkflowRunner};
use FFMpeg\Format\Hls\Workflow\Value\{ContainerPath, InputId, RenditionId};
use PHPUnit\Framework\TestCase;
use FFMpeg\Format\Hls\RunReport;
use Symfony\Component\Process\Process;

final class WorkflowControlTest extends TestCase
{
    public function testPauseCancelDeadlineAndReuse(): void
    {
        if (PHP_OS_FAMILY === 'Windows') self::markTestSkipped('Private POSIX fixture.');
        $root = sys_get_temp_dir().'/f24-'.bin2hex(random_bytes(10));
        mkdir($root, 0700);
        try {
            mkdir($root.'/private', 0700);
            (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=640x360:rate=25', '-t', '6',
                '-c:v', 'libx264', '-movflags', '+faststart', $root.'/input.mp4']))->mustRun();
            $checkpoint = new WorkflowCheckpoint($root.'/private', 'control', random_bytes(32));
            $output = HlsOutput::create(ContainerPath::from($root.'/target'))
                ->rendition(Rendition::create(RenditionId::named('low'), 320, 180, 300000))
                ->rendition(Rendition::create(RenditionId::named('high'), 640, 360, 750000));
            $plan = WorkflowPlan::create()->input(InputId::named('source'), ContainerPath::from($root.'/input.mp4'))->output($output);
            $runner = new WorkflowRunner();
            foreach (['paused', 'cancelled', 'timed_out', 'completed'] as $index => $expected) {
                $events = [];
                $listener = static function (array $event) use (&$events, &$control, $index) {
                    $events[] = $event;
                    if ($index === 0 && $event['stage'] === 'encode:low' && $event['percent'] > 0) $control->pause();
                    if ($index === 1 && $event['stage'] === 'encode:high' && $event['percent'] > 20) $control->cancel();
                    if ($index === 3 && $event['stage'] === 'complete') throw new \RuntimeException('observer');
                };
                $control = new WorkflowControl($listener, null, null, $index === 2 ? 0.001 : null);
                $snapshot = new RunReport();
                try {
                    $result = $runner->executeResumable($plan, $checkpoint, $index !== 0, $snapshot, $control);
                    self::assertSame($snapshot->jsonSerialize(), $result->runReport());
                    $saved = $checkpoint->status();
                    $original = $snapshot->jsonSerialize();
                    $other = new WorkflowCheckpoint($root.'/private', 'other', random_bytes(32));
                    try {
                        $runner->executeResumable($plan, $other, false, $snapshot, new WorkflowControl());
                        self::fail('Successful report reused');
                    } catch (\LogicException $rejected) {
                        self::assertSame($original, $snapshot->jsonSerialize());
                        self::assertSame($saved, $checkpoint->status());
                        self::assertNull($other->status());
                    }
                    self::assertSame('completed', $expected);
                } catch (\RuntimeException $error) {
                    self::assertNotSame('completed', $expected, $error->getMessage());
                }
                $state = $checkpoint->status();
                self::assertSame($expected === 'completed' ? 'success' : 'failed', $snapshot->jsonSerialize()['status']);
                self::assertSame([$expected], array_values(array_diff(array_column($events, 'status'), ['running', 'publishing'])));
                if ($expected !== 'completed') self::assertNull(end($events)['etaSeconds']);
                self::assertStringNotContainsString($root, json_encode($snapshot));
                self::assertSame($expected, $state['status']);
                self::assertSame(['pause', 'cancel', 'rendition_timeout', null][$index], $state['reason']);
                self::assertSame($state['status'], end($events)['status']);
                self::assertSame($state['revision'], end($events)['revision']);
                self::assertSame($index + 1, $state['attempt']);
                self::assertSame(1, $state['tracks']['vlow']['attempt']);
                if ($index === 0) {
                    self::assertSame(20.0, end($events)['percent']);
                    self::assertSame('validated:low', end($events)['stage']);
                }
                if ($index === 3) {
                    self::assertSame(['low'], $state['reused']);
                    self::assertNotContains('encode:low', array_column($events, 'stage'));
                }
                self::assertSame($expected === 'completed', is_dir($root.'/target'));
                self::assertSame(range(1, count($events)), array_column($events, 'sequence'));
                $values = array_column($events, 'percent');
                self::assertSame($expected === 'completed', end($values) === 100.0);
                sort($values);
                self::assertSame($values, array_column($events, 'percent'));
                self::assertNull($events[0]['etaSeconds']);
                self::assertStringNotContainsString($root, json_encode($events, JSON_THROW_ON_ERROR));
            }
            $preview = $checkpoint->previewCleanup();
            self::assertSame('release', $preview['mode']);
            self::assertGreaterThan(0, $preview['bytes']);
            $hashes = hash_file('sha256', $result->masterPlaylist());
            $job = $root.'/private/'.hash('sha256', 'control');
            $foreign = dirname($job.'/'.array_key_first($preview['files'])).'/unowned';
            file_put_contents($foreign, 'keep');
            $saved = $checkpoint->status();
            $busy = fopen($job.'/lock', 'r+');
            self::assertTrue(flock($busy, LOCK_EX | LOCK_NB));
            try {
                $checkpoint->cleanup();
                self::fail('Concurrent release');
            } catch (\RuntimeException $error) {
                self::assertSame($saved, $checkpoint->status());
            } finally {
                fclose($busy);
            }
            try {
                $checkpoint->abandon();
                self::fail('Abandoning a completed job');
            } catch (\RuntimeException $error) {
                self::assertSame($saved, $checkpoint->status());
            }
            $released = $checkpoint->cleanup();
            self::assertContains(substr($foreign, strlen($job) + 1), $released['retained']);
            self::assertSame('keep', file_get_contents($foreign));
            self::assertSame('release', $checkpoint->status()['disposal']);
            self::assertSame(array_keys($preview['files']), $released['deleted']);
            self::assertSame([], $released['failed']);
            self::assertSame([], $checkpoint->cleanup()['deleted']);
            self::assertSame($hashes, hash_file('sha256', $result->masterPlaylist()));
        } finally {
            $files = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
            foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }
}
