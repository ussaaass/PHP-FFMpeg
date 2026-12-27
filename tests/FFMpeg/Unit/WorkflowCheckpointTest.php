<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\Format\Hls\Workflow\WorkflowCheckpoint;
use FFMpeg\Format\Hls\Workflow\RenditionFiles;
use PHPUnit\Framework\TestCase;
use FFMpeg\Format\Hls\Workflow\WorkflowPublication;
use FFMpeg\Format\Hls\Workflow\WorkflowControl;

final class WorkflowCheckpointTest extends TestCase
{
    private string $root;
    private string $key;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/f24-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        $this->key = random_bytes(32);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/*') as $dir) {
            foreach (scandir($dir) as $file) if ($file !== '.' && $file !== '..') unlink($dir.'/'.$file);
            rmdir($dir);
        }
        rmdir($this->root);
    }

    private function conflict(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected conflict');
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString($this->root, $e->getMessage());
        }
    }

    public function testTargetLockSpansRootsAndAliases(): void
    {
        $parent = dirname($this->root);
        $name = basename($this->root).'-media';
        $lock = new WorkflowPublication($parent.'/'.$name);
        try {
            $this->conflict(fn () => new WorkflowPublication($this->root.'/../'.$name));
        } finally {
            $lock->release();
        }
        $other = new WorkflowPublication($this->root.'/../'.$name);
        self::assertSame(realpath($parent).'/'.$name, $other->target());
        $other->release();
        unlink($parent.'/.f24-lock-'.$name);
    }

    public function testVerifyTerminalEvents(): void
    {
        $job = new WorkflowCheckpoint($this->root, 'verify', $this->key);
        $identity = ['tracks' => [['low', 320, 180]]];
        foreach (['cancelled', 'paused', 'timed_out', 'failed'] as $index => $status) {
            $events = [];
            $control = new WorkflowControl(static function ($event) use (&$events) {
                $events[] = $event;
                if ($event['status'] !== 'running') throw new \Exception('observer');
            }, timeout: $index === 2 ? 0.001 : null);
            $control->start();
            $job->begin($identity, $index !== 0, $control);
            $control->bind($job->status(), 10);
            if ($index === 0) $control->cancel();
            if ($index === 1) $control->pause();
            if ($index === 2) usleep(5000);
            try {
                if ($index === 3) throw new \RuntimeException('verification');
                $control->guard(true);
            } catch (\RuntimeException $expected) {
                $job->finish(false);
            }
            self::assertSame(['running', $status], array_column($events, 'status'));
            self::assertSame([1, 2], array_column($events, 'sequence'));
            $state = $job->status();
            foreach (['stage', 'revision', 'attempt', 'run', 'status', 'reason'] as $field) {
                self::assertSame($state[$field], $events[1][$field]);
            }
        }
    }

    public function testSegmentBudgetIsFiniteAndIncludesTheBoundary(): void
    {
        $base = $this->root.'/vlow';
        mkdir($base, 0700);
        file_put_contents($base.'/init_low.mp4', 'init');
        $lines = ['#EXTM3U', '#EXT-X-MAP:URI="init_low.mp4"'];
        for ($i = 0; $i < 4096; ++$i) {
            $name = sprintf('segment_%05d.m4s', $i);
            $lines[] = '#EXTINF:2.000000,';
            $lines[] = $name;
            file_put_contents($base.'/'.$name, 'fixture');
        }
        $index = $base.'/index.m3u8';
        file_put_contents($index, implode("\n", $lines)."\n#EXT-X-ENDLIST\n");
        self::assertCount(4096, RenditionFiles::inspect($this->root, 'low')['times']);
        file_put_contents($base.'/segment_04096.m4s', 'fixture');
        file_put_contents($index, implode("\n", $lines)."\n#EXTINF:2.000000,\nsegment_04096.m4s\n#EXT-X-ENDLIST\n");
        $this->conflict(fn () => RenditionFiles::inspect($this->root, 'low'));
    }

    public function testExtendedManifestBudgetAndBoundedRead(): void
    {
        $checkpoint = new WorkflowCheckpoint($this->root, 'capacity', $this->key);
        $identity = ['tracks' => [['low']], 'fixture' => str_repeat('a', 1048576)];
        $checkpoint->begin($identity, false);
        $checkpoint->finish(false);
        self::assertSame($identity, $checkpoint->status()['identity']);
        $file = glob($this->root.'/*/state.json')[0];
        $handle = fopen($file, 'r+');
        self::assertTrue(ftruncate($handle, 16777217));
        fclose($handle);
        $this->conflict(fn () => $checkpoint->status());
    }

    public function testExplicitAttemptsAndLock(): void
    {
        $a = new WorkflowCheckpoint($this->root, '../../job', $this->key);
        $b = new WorkflowCheckpoint($this->root, '../../job', $this->key);
        $identity = ['tracks' => [['low']]];
        self::assertNull($a->status());
        $a->begin($identity, false);
        $this->conflict(fn () => $b->begin($identity, true));
        $a->finish(false);
        $failed = $a->status();
        self::assertSame('failed', $failed['status']);
        $this->conflict(fn () => $b->begin($identity, false));
        $this->conflict(fn () => $b->begin($identity + ['extra' => 1], true));
        self::assertSame($failed, $b->status());
        $b->begin($identity, true);
        self::assertSame(2, $b->status()['attempt']);
        self::assertNotSame($failed['run'], $b->status()['run']);
        $b->stage('publish');
        $b->finish(false);
        self::assertSame('publishing', $a->status()['status']);
        $this->conflict(fn () => $a->begin($identity, true));
    }

    public function testInvalidStateAndLinks(): void
    {
        $a = new WorkflowCheckpoint($this->root, 'job', $this->key);
        $a->begin(['tracks' => []], false);
        $a->finish(false);
        $path = glob($this->root.'/*/state.json')[0];
        $file = file_get_contents($path);
        $this->conflict(fn () => (new WorkflowCheckpoint($this->root, 'job', random_bytes(32)))->status());
        foreach (['{', substr($file, 0, -1), str_repeat('x', 1048577), str_replace('failed', 'passed', $file)] as $bad) {
            file_put_contents($path, $bad);
            $this->conflict(fn () => $a->status());
        }
        unlink($path);
        symlink(__FILE__, $path);
        $this->conflict(fn () => $a->status());
    }
}
