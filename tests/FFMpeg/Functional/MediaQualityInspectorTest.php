<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Inspection\MediaQualityInspector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class MediaQualityInspectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quality-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/*') as $file) unlink($file);
        rmdir($this->root);
    }

    private function clip(string $source, array $options = []): string
    {
        $path = $this->root.'/clip.mp4';
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', $source, ...$options,
            '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', $path]))->mustRun();
        return $path;
    }

    public function testMotionAndTwoSilentTracks(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=3', ['-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=mono:d=3',
            '-map', '0:v', '-map', '1:a', '-map', '1:a', '-c:a', 'aac']);
        $report = (new MediaQualityInspector())->inspect($path, 4.0);
        self::assertSame('complete', $report['status']);
        self::assertTrue($report['durationMismatch']);
        self::assertSame([0, 1, 2], array_column($report['streams'], 'index'));
        [$video, $first, $second] = $report['streams'];
        self::assertSame('progressive', $video['fieldOrder']);
        self::assertArrayHasKey('idetInterlacedCandidates', $video);
        self::assertSame(0, $video['backwardDts']);
        self::assertSame(['black' => [], 'freeze' => []], $video['intervals']);
        foreach ([$first, $second] as $track) {
            self::assertSame(0, $track['possibleClippingFrames']);
            self::assertEqualsWithDelta(0, $track['intervals']['silence'][0]['start'], 0.03);
            self::assertEqualsWithDelta(3, $track['intervals']['silence'][0]['end'], 0.03);
        }
    }

    public function testStillAndBlackTailDoNotBlock(): void
    {
        $path = $this->clip('color=white:s=160x90:r=10:d=4', ['-vf', "drawbox=color=black:t=fill:enable='gte(t,2)'"]);
        $report = (new MediaQualityInspector())->inspect($path, 4.5);
        self::assertSame('complete', $report['status']);
        self::assertFalse($report['durationMismatch']);
        $intervals = $report['streams'][0]['intervals'];
        self::assertCount(1, $intervals['black']);
        self::assertEqualsWithDelta(2, $intervals['black'][0]['start'], 0.1);
        self::assertEqualsWithDelta(4, $intervals['black'][0]['end'], 0.1);
        self::assertEqualsWithDelta(0, $intervals['freeze'][0]['start'], 0.1);
        self::assertEqualsWithDelta(2, $intervals['freeze'][0]['end'], 0.1);
    }

    public function testBordersAndShortBlackFlash(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=3', ['-vf', "pad=160:120:0:14,drawbox=color=black:t=fill:enable='between(t,1,1.4)'"]);
        $report = (new MediaQualityInspector())->inspect($path);
        self::assertSame('complete', $report['status']);
        self::assertGreaterThan(10, $report['streams'][0]['borderFrames']);
        self::assertSame([], $report['streams'][0]['intervals']['black']);
    }

    public function testTruncatedMediaCannotPass(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=5');
        $handle = fopen($path, 'r+b');
        ftruncate($handle, intdiv(filesize($path), 2));
        fclose($handle);
        $report = (new MediaQualityInspector())->inspect($path);
        self::assertNotSame('complete', $report['status']);
        self::assertStringNotContainsString($path, json_encode($report));
    }

    public function testExplicitCorruptionAndBackwardsDts(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=2');
        $probe = $this->root.'/probe';
        file_put_contents($probe, <<<'SH'
#!/bin/sh
case "$*" in
  *packet=*) printf 'stream_index=0|dts=10|flags=K__\nstream_index=0|dts=9|flags=__C\n' ;;
  *) exec ffprobe "$@" ;;
esac
SH);
        chmod($probe, 0700);
        $report = (new MediaQualityInspector($probe))->inspect($path);
        self::assertSame('blocked', $report['status']);
        self::assertSame(1, $report['streams'][0]['corruptPackets']);
        self::assertSame(1, $report['streams'][0]['backwardDts']);
        file_put_contents($probe, str_replace('__C', '___', file_get_contents($probe)));
        $report = (new MediaQualityInspector($probe))->inspect($path);
        self::assertSame('complete', $report['status']);
        self::assertSame(1, $report['streams'][0]['backwardDts']);
    }

    public function testFullScaleMetadataAndMissingMeasurements(): void
    {
        $path = $this->root.'/audio.wav';
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'anullsrc=r=8000:cl=mono:d=1', $path]))->mustRun();
        $tool = $this->root.'/decoder';
        file_put_contents($tool, <<<'SH'
#!/bin/sh
printf 'frame:0 pts:0 pts_time:0\nlavfi.astats.Overall.Peak_level=-0.000265\nframe:1 pts:1 pts_time:0.5\nlavfi.astats.Overall.Peak_level=-3.0\n'
SH);
        chmod($tool, 0700);
        $inspector = new MediaQualityInspector(ffmpeg: $tool);
        $report = $inspector->inspect($path);
        self::assertSame('complete', $report['status']);
        self::assertSame(1, $report['streams'][0]['possibleClippingFrames']);
        file_put_contents($tool, "#!/bin/sh\nexit 0\n");
        self::assertSame('incomplete', $inspector->inspect($path)['status']);
    }

    public function testToolFailureIsNotCorruption(): void
    {
        $path = $this->clip('testsrc2=s=160x90:r=10:d=2');
        $report = (new MediaQualityInspector(ffmpeg: 'ffprobe'))->inspect($path);
        self::assertSame('incomplete', $report['status']);
        self::assertSame(['decode_or_filter:0'], $report['failures']);
        self::assertFalse($report['streams'][0]['decoded']);
        $this->expectException(\InvalidArgumentException::class);
        (new MediaQualityInspector())->inspect($path, NAN);
    }
}
