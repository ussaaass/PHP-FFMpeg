<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Preview\CoverSelector;
use FFMpeg\Preview\MotionPreview;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class MotionPreviewTest extends TestCase
{
    private string $root;
    private string $path;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/motion-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->path = $this->root.'/clip.mp4';
        $filter = "drawbox=x=0:y=0:w=48:h=48:color=red:t=fill,drawbox=w=48:h=48:color=blue:t=fill:enable='gte(t,3)',"
            ."drawbox=color=black:t=fill:enable='between(t,1.5,2.9)'";
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=s=160x90:r=10:d=6',
            '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=mono:d=6', '-vf', $filter, '-c:v', 'libx264', '-c:a', 'aac',
            '-movflags', '+faststart', $this->path]))->mustRun();
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->root) as $item) {
            if ($item->isDir()) {
                foreach (new \FilesystemIterator($item->getPathname()) as $file) unlink($file->getPathname());
                rmdir($item->getPathname());
            } else unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testOrderBlackExclusionsTailAndNoAudio(): void
    {
        $dir = $this->root.'/out';
        $report = (new MotionPreview())->generate($this->path, $dir, [3500, 500, 1800, 4100, 5500],
            width: 160, height: 90, fps: 10, excludeMs: [[4000, 4500]]);
        self::assertSame([3500, 500, 5500], array_column($report['segments'], 'startMs'));
        self::assertSame([4000, 1500, 6000], array_column($report['segments'], 'endMs'));
        self::assertSame(2000, $report['durationMs']);
        $file = $dir.'/'.$report['file'];
        self::assertSame(filesize($file), $report['bytes']);
        $probe = (new Process(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_name,nb_frames', '-of', 'json', $file]))->mustRun();
        self::assertSame([['codec_name' => 'h264', 'nb_frames' => '20']], json_decode($probe->getOutput(), true)['streams']);
        $rgb = (new Process(['ffmpeg', '-v', 'error', '-i', $file, '-vf', 'crop=20:20:8:8,scale=1:1',
            '-pix_fmt', 'rgb24', '-f', 'rawvideo', 'pipe:1']))->mustRun()->getOutput();
        for ($i = 0; $i < 20; ++$i) {
            self::assertGreaterThan(180, ord($rgb[3 * $i + ($i >= 5 && $i < 15 ? 0 : 2)]));
        }
    }

    public function testCoverTimeAndFractionalFrameBudget(): void
    {
        $cover = (new CoverSelector())->generate($this->path, $this->root.'/cover', manualMs: 3010)[0];
        $report = (new MotionPreview())->generate($this->path, $this->root.'/out', [$cover['timeMs']], segmentMs: 1050);
        self::assertSame(3100, $report['segments'][0]['startMs']);
        self::assertSame(1000, $report['durationMs']);
        self::assertSame(15, $report['segments'][0]['frames']);
    }

    public function testExcludedAndTooShortLeaveNoFiles(): void
    {
        $dir = $this->root.'/out';
        self::assertNull((new MotionPreview())->generate($this->path, $dir, [1500, 3000, 5999], excludeMs: [[3000, 4000]]));
        self::assertDirectoryDoesNotExist($dir);
    }

    public function testBudgetFailureCleansDirectory(): void
    {
        $dir = $this->root.'/out';
        try {
            (new MotionPreview())->generate($this->path, $dir, [0], maxBytes: 50);
            self::fail('Expected byte budget failure');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('byte budget', $error->getMessage());
            self::assertDirectoryDoesNotExist($dir);
        }
    }

    public function testInvalidOptionsAndDamagedInput(): void
    {
        $preview = new MotionPreview();
        foreach ([[[]], [[6000]], [['0']], [[0, 100], 16000], [[0], 'fps' => 0], [[0], 'excludeMs' => [[500, 0]]]] as $args) {
            try {
                $preview->generate($this->path, $this->root.'/out', ...$args);
                self::fail('Expected invalid argument');
            } catch (\InvalidArgumentException $error) {
                self::assertDirectoryDoesNotExist($this->root.'/out');
            }
        }
        $handle = fopen($this->path, 'r+b');
        ftruncate($handle, intdiv(filesize($this->path), 2));
        fclose($handle);
        $this->expectException(\UnexpectedValueException::class);
        $preview->generate($this->path, $this->root.'/out', [0]);
    }
}
