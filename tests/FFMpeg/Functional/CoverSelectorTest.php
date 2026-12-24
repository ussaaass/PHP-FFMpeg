<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Capabilities\FFMpegCapabilities;
use FFMpeg\Preview\CoverSelector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class CoverSelectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/covers-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->root) as $item) {
            if ($item->isDir()) {
                foreach (new \FilesystemIterator($item->getPathname()) as $file) unlink($file->getPathname());
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($this->root);
    }

    private function clip(string $source): string
    {
        $path = $this->root.'/clip.mp4';
        (new Process(['ffmpeg', '-nostdin', '-v', 'error', '-f', 'lavfi', '-i', $source,
            '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', $path]))->mustRun();
        return $path;
    }

    public function testRankedMotionAndBlackTail(): void
    {
        $path = $this->clip("testsrc2=s=160x90:r=10:d=12,drawbox=color=black:t=fill:enable='gte(t,8)'");
        $dir = $this->root.'/out';
        $covers = (new CoverSelector())->generate($path, $dir, limit: 2);
        self::assertCount(2, $covers);
        self::assertCount(2, glob($dir.'/*'));
        self::assertGreaterThanOrEqual($covers[1]['score'], $covers[0]['score']);
        self::assertGreaterThanOrEqual(600, abs($covers[0]['timeMs'] - $covers[1]['timeMs']));
        foreach ($covers as $cover) {
            self::assertGreaterThanOrEqual(1200, $cover['timeMs']);
            self::assertLessThan(8000, $cover['timeMs']);
            self::assertSame([], $cover['warnings']);
            self::assertContains('sharp', $cover['reasons']);
            self::assertArrayNotHasKey('blocks', $cover);
            self::assertSame([640, 360], array_slice(getimagesize($dir.'/'.$cover['file']), 0, 2));
        }
    }

    public function testManualBlackRetainsWarningsAndRealTimestamp(): void
    {
        $path = $this->clip('color=black:s=160x90:r=10:d=3');
        $selector = new CoverSelector();
        self::assertSame([], $selector->generate($path, $this->root.'/auto'));
        self::assertSame([], glob($this->root.'/auto/*'));
        $dir = $this->root.'/manual';
        $covers = $selector->generate($path, $dir, width: 240, height: 320, manualMs: 501);
        self::assertCount(1, $covers);
        self::assertSame(600, $covers[0]['timeMs']);
        self::assertContains('manual', $covers[0]['reasons']);
        foreach (['black', 'freeze', 'poor_exposure', 'low_contrast', 'blur'] as $warning) {
            self::assertContains($warning, $covers[0]['warnings']);
        }
        self::assertSame([240, 320], array_slice(getimagesize($dir.'/'.$covers[0]['file']), 0, 2));
    }

    public function testDetailedStillRejectedByFreezeDetection(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=0.1,tpad=stop_mode=clone:stop_duration=3');
        $selector = new CoverSelector();
        self::assertSame([], $selector->generate($path, $this->root.'/auto'));
        $manual = $selector->generate($path, $this->root.'/manual', manualMs: 1000)[0];
        self::assertContains('freeze', $manual['warnings']);
        self::assertContains('sharp', $manual['reasons']);
    }

    public function testSimilarMovingFramesYieldOneCover(): void
    {
        $path = $this->clip('testsrc2=s=320x180:r=10:d=3,crop=80:60,pad=320:180:0:0:gray,drawgrid=w=20:h=20:t=2:c=white');
        $covers = (new CoverSelector())->generate($path, $this->root.'/auto', limit: 10);
        self::assertCount(1, $covers);
    }

    public function testBlurredMotionIsNotRecommended(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=3,gblur=sigma=10');
        $selector = new CoverSelector();
        self::assertSame([], $selector->generate($path, $this->root.'/auto'));
        $manual = $selector->generate($path, $this->root.'/manual', manualMs: 1000)[0];
        self::assertContains('blur', $manual['warnings']);
        self::assertGreaterThan(15, $manual['metrics']['contrast']);
    }

    public function testShortClipAndManualBounds(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=0.5');
        $selector = new CoverSelector();
        self::assertSame([], $selector->generate($path, $this->root.'/auto'));
        self::assertSame(0, $selector->generate($path, $this->root.'/manual', manualMs: 0)[0]['timeMs']);
        $this->expectException(\InvalidArgumentException::class);
        $selector->generate($path, $this->root.'/bad', manualMs: 500);
    }

    public function testNoFrameAfterManualTimeCleansOutput(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=1');
        $dir = $this->root.'/out';
        try {
            (new CoverSelector())->generate($path, $dir, manualMs: 999);
            self::fail('Expected missing frame');
        } catch (\RuntimeException $error) {
            self::assertDirectoryDoesNotExist($dir);
        }
    }

    public function testManualCannotBypassCorruption(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=5');
        $file = fopen($path, 'r+b');
        ftruncate($file, intdiv(filesize($path), 2));
        fclose($file);
        $this->expectException(\UnexpectedValueException::class);
        (new CoverSelector())->generate($path, $this->root.'/manual', manualMs: 0);
    }

    public function testOverexposedMotion(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=3,drawbox=w=130:h=90:color=white:t=fill');
        $selector = new CoverSelector();
        self::assertSame([], $selector->generate($path, $this->root.'/auto'));
        $manual = $selector->generate($path, $this->root.'/manual', manualMs: 1000)[0];
        self::assertContains('poor_exposure', $manual['warnings']);
        self::assertGreaterThan(0.65, $manual['metrics']['clippedRatio']);
    }

    public function testRejectsExistingOutputsAndInvalidOptions(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=2');
        $selector = new CoverSelector();
        foreach ([['limit' => 0], ['limit' => 11], ['width' => 33], ['height' => 4100], ['format' => 'png'], ['manualMs' => -1]] as $args) {
            try {
                $selector->generate($path, $this->root.'/out', ...$args);
                self::fail('Expected invalid settings');
            } catch (\InvalidArgumentException $error) {
                self::assertDirectoryDoesNotExist($this->root.'/out');
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $selector->generate($path, $this->root);
    }

    public function testWebpCapability(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=2');
        if ((new FFMpegCapabilities())->inspect(true)['trials']['libwebp']['status'] !== 'passed') {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('WebP encoding and readback required');
        }
        $covers = (new CoverSelector())->generate($path, $this->root.'/webp', format: 'webp', manualMs: 500);
        self::assertSame('cover-000000500.webp', $covers[0]['file']);
    }
}
