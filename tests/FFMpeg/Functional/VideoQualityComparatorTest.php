<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Inspection\VideoQualityComparator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class VideoQualityComparatorTest extends TestCase
{
    private string $root;
    private string $ref;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/f17-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->ref = $this->make('ref', ['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=25:d=5', '-c:v', 'libx264', '-crf', '14']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/*') as $file) unlink($file);
        rmdir($this->root);
    }

    private function make(string $name, array $args): string
    {
        $path = $this->root.'/'.$name.'.mp4';
        (new Process(['ffmpeg', '-nostdin', '-v', 'error', ...$args, $path]))->mustRun();
        return $path;
    }

    public function testIdenticalAndDegradedWithPartialTail(): void
    {
        $compare = new VideoQualityComparator();
        $same = $compare->compare($this->ref, $this->ref);
        self::assertSame(125, $same['frames']);
        self::assertSame([50, 50, 25], array_column($same['segments'], 'frames'));
        self::assertSame(5000000, $same['segments'][2]['endUs']);
        self::assertSame(1.0, $same['overall']['ssim']['mean']);
        self::assertSame('inf', $same['overall']['psnrDb']['mean']);
        self::assertSame('inf', $same['segmentP05']['psnrDb']);
        self::assertStringNotContainsString($this->root, json_encode($same, JSON_THROW_ON_ERROR));
        $low = $this->make('low', ['-i', $this->ref, '-vf', 'gblur=sigma=2', '-c:v', 'libx264', '-crf', '38']);
        $report = $compare->compare($this->ref, $low);
        self::assertLessThan(0.98, $report['overall']['ssim']['mean']);
        self::assertLessThan(40, $report['overall']['psnrDb']['mean']);
        self::assertSame('neighbor_check', $report['alignment']);
        self::assertSame('vmaf_v0.6.1', $report['vmaf']['model']);
        self::assertSame($same['vmaf'], $report['vmaf']);
        if ($report['vmaf']['status'] === 'measured') {
            self::assertLessThan($same['overall']['vmaf']['mean'], $report['overall']['vmaf']['mean']);
        }
        foreach ($report['overall'] as $name => $metric) {
            $means = array_map(static fn ($s) => $s['metrics'][$name]['mean'], $report['segments']);
            self::assertSame(min($means), $report['segmentP05'][$name]);
            self::assertLessThan($metric['mean'], $metric['p05']);
        }
    }

    public function testRetimedFrameShiftIsRejected(): void
    {
        $shift = $this->make('shift', ['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=25:d=5.04',
            '-vf', 'trim=start_frame=1,setpts=PTS-STARTPTS', '-c:v', 'libx264', '-crf', '18']);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('frame shift');
        (new VideoQualityComparator())->compare($this->ref, $shift);
    }

    public function testOffsetTruncationColorAndSizeAreRejected(): void
    {
        foreach (['offset' => ['-c:v', 'copy', '-output_ts_offset', '0.04'], 'short' => ['-t', '4'],
            'color' => ['-c:v', 'libx264', '-colorspace', 'bt709'], 'scaled' => ['-vf', 'scale=160:90']] as $name => $args) {
            $other = $this->make($name, ['-i', $this->ref, ...$args]);
            try {
                (new VideoQualityComparator())->compare($this->ref, $other);
                self::fail('Expected rejection of '.$name);
            } catch (\UnexpectedValueException $error) {
                self::assertStringContainsString('timelines or formats differ', $error->getMessage());
            }
        }
    }

    public function testMissingModelPreservesNativeMetricsAndStaticUncertainty(): void
    {
        $still = $this->make('still', ['-f', 'lavfi', '-i', 'color=gray:s=160x90:r=10:d=1', '-c:v', 'libx264']);
        $report = (new VideoQualityComparator())->compare($still, $still, model: 'vmaf_missing');
        self::assertSame('skipped', $report['vmaf']['status']);
        self::assertContains($report['vmaf']['reason'], ['model_missing', 'filter_missing']);
        self::assertSame(['ssim', 'psnrDb'], array_keys($report['overall']));
        self::assertSame('inconclusive', $report['alignment']);
        self::assertSame('unknown', $report['format']['color_range']);
    }

    public function testMissingFilterAndFailedExecutionAreDistinct(): void
    {
        $tool = $this->root.'/encoder';
        file_put_contents($tool, <<<'SH'
#!/bin/sh
case "$*" in
  *-filters*) ffmpeg "$@" | grep -v libvmaf ;;
  *-filter_complex*) exec ffmpeg "$@" ;;
  *) exec ffmpeg "$@" ;;
esac
SH);
        chmod($tool, 0700);
        $compare = new VideoQualityComparator(ffmpeg: $tool);
        $result = $compare->compare($this->ref, $this->ref);
        self::assertSame('filter_missing', $result['vmaf']['reason']);
        self::assertArrayNotHasKey('vmaf', $result['overall']);
        self::assertSame(1.0, $result['overall']['ssim']['mean']);
        file_put_contents($tool, str_replace('*-filter_complex*) exec ffmpeg "$@"', '*-filter_complex*) exit 7', file_get_contents($tool)));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Video metric execution failed');
        $compare->compare($this->ref, $this->ref);
    }

    public function testModelIsNotAFilterExpression(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new VideoQualityComparator())->compare($this->ref, $this->ref, model: 'vmaf_v0.6.1:log_path=other');
    }
}
