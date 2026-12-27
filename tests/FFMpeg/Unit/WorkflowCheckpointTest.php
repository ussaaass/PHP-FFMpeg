<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\Format\Hls\Workflow\WorkflowCheckpoint;
use PHPUnit\Framework\TestCase;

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
