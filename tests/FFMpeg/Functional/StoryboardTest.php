<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Capabilities\FFMpegCapabilities;
use FFMpeg\Preview\Storyboard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class StoryboardTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/storyboard-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/out/*') as $file) unlink($file);
        if (is_dir($this->root.'/out')) rmdir($this->root.'/out');
        if (is_file($this->root.'/clip.mp4')) unlink($this->root.'/clip.mp4');
        rmdir($this->root);
    }

    private function clip(string $duration): string
    {
        $path = $this->root.'/clip.mp4';
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', "testsrc2=size=120x90:rate=5:duration=$duration",
            '-c:v', 'mpeg4', $path]))->mustRun();
        return $path;
    }

    public function testPageAndTail(): void
    {
        $dir = $this->root.'/out';
        $index = (new Storyboard())->generate($this->clip('23'), $dir);
        self::assertSame($index, json_decode(file_get_contents($dir.'/index.json'), true));
        self::assertCount(2, glob($dir.'/*.jpg'));
        self::assertSame([5000, 10000, 15000, 20000, 23000], array_column($index['cues'], 'endMs'));
        self::assertSame([0, 160, 0, 160, 0], array_column($index['cues'], 'x'));
        self::assertSame([0, 0, 90, 90, 0], array_column($index['cues'], 'y'));
        $vtt = file_get_contents($dir.'/index.vtt');
        self::assertSame(5, substr_count($vtt, ' --> '));
        self::assertStringContainsString("00:00:20.000 --> 00:00:23.000\nsheet-00002.jpg#xywh=0,0,160,90", $vtt);
    }

    public function testShortClipAndNoOverwrite(): void
    {
        $path = $this->clip('0.4');
        $dir = $this->root.'/out';
        $generator = new Storyboard();
        self::assertSame([400], array_column($generator->generate($path, $dir)['cues'], 'endMs'));
        $this->expectException(\InvalidArgumentException::class);
        $generator->generate($path, $dir);
    }

    public function testExactPageAfterFailedExtraction(): void
    {
        $path = $this->clip('10');
        $dir = $this->root.'/out';
        try {
            (new Storyboard(ffmpeg: 'ffprobe'))->generate($path, $dir);
            self::fail('Expected extraction failure');
        } catch (\RuntimeException $e) {
            self::assertDirectoryDoesNotExist($dir);
        }
        $index = (new Storyboard())->generate($path, $dir, 5, 2, 1);
        self::assertSame([5000, 10000], array_column($index['cues'], 'endMs'));
        self::assertCount(1, glob($dir.'/*.jpg'));
    }

    public function testWebpRequiresUsableEncoder(): void
    {
        $path = $this->clip('6');
        $dir = $this->root.'/out';
        if ((new FFMpegCapabilities())->inspect(true)['trials']['libwebp']['status'] !== 'passed') {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('WebP encoding and readback required');
        }
        (new Storyboard())->generate($path, $dir, columns: 1, rows: 1, format: 'webp');
        self::assertCount(2, glob($dir.'/*.webp'));
    }
}
