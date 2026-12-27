<?php

namespace Tests\FFMpeg\Unit;

use FFMpeg\Capabilities\FFMpegCapabilities;
use PHPUnit\Framework\TestCase;

final class FFMpegCapabilitiesTest extends TestCase
{
    private string $state;

    protected function setUp(): void
    {
        $this->state = tempnam(sys_get_temp_dir(), 'f01-');
        file_put_contents($this->state, 'old');
    }

    protected function tearDown(): void
    {
        unlink($this->state);
    }

    private function probe(float $timeout = 3.0): FFMpegCapabilities
    {
        return new FFMpegCapabilities([PHP_BINARY, '-n', dirname(__DIR__, 2).'/fixtures/f01-ffmpeg.php', $this->state], $timeout);
    }

    public function testVideoDepthAndDeviceEvidence(): void
    {
        file_put_contents($this->state, 'absent');
        $rows = $this->probe()->videoTrials(['h264_videotoolbox', 'hevc_amf'])['video'];
        self::assertSame('device_unavailable', $rows['h264_videotoolbox'][8]['reason']);
        self::assertSame(-12908, $rows['h264_videotoolbox'][8]['sessionStatus']);
        self::assertSame('unsupported', $rows['h264_videotoolbox'][10]['status']);
        self::assertSame('missing', $rows['hevc_amf'][10]['status']);
        file_put_contents($this->state, 'devices');
        $rows = $this->probe()->videoTrials(['hevc_amf'])['video'];
        self::assertTrue($rows['hevc_amf'][8]['readback']);
        self::assertSame('unexpected_depth', $rows['hevc_amf'][10]['reason']);
        self::assertFalse($rows['hevc_amf'][8]['vodVerified']);
        $nvenc = $this->probe()->videoTrials(['h264_nvenc'], nvencGpu: 2)['video'];
        self::assertSame('gpu:2', $nvenc['h264_nvenc'][8]['deviceSelection']);
        self::assertSame('unexpected_depth', $nvenc['h264_nvenc'][10]['reason']);
    }

    public function testSelectedEncodersOnly(): void
    {
        file_put_contents($this->state, 'devices');
        $report = $this->probe()->inspect(true, ['hevc_amf', 'av1_qsv']);
        self::assertSame(['hevc_amf', 'av1_qsv'], array_keys($report['trials']));
        self::assertSame(['passed', 'passed'], array_column($report['trials'], 'status'));
        $this->expectException(\InvalidArgumentException::class);
        $this->probe()->inspect(true, ['unknown']);
    }

    public function testInventoryRefreshesWithoutPromotingListedEncoders(): void
    {
        $probe = $this->probe();
        $old = $probe->inspect();
        self::assertSame('6.1', $old['version']);
        self::assertSame(['mjpeg'], $old['encoders']);
        self::assertSame(['h264'], $old['decoders']);
        self::assertSame(['scale', 'tile'], $old['filters']);
        self::assertSame([], $old['hwaccels']);
        self::assertSame('missing', $old['trials']['libwebp']['status']);
        file_put_contents($this->state, 'new');
        $new = $probe->inspect();
        self::assertSame('9.1', $new['version']);
        self::assertSame(['listed' => true, 'status' => 'untested'], $new['trials']['libwebp']);
    }

    public function testDeviceTrialsAreIndependent(): void
    {
        file_put_contents($this->state, 'devices');
        $trials = $this->probe()->inspect(true)['trials'];
        foreach (['h264_nvenc', 'hevc_amf', 'av1_qsv', 'h264_vaapi', 'libx265'] as $encoder) {
            self::assertSame('passed', $trials[$encoder]['status'], $encoder);
        }
        self::assertSame('missing', $trials['hevc_qsv']['status']);
        self::assertSame('failed', $trials['h264_videotoolbox']['status']);
    }

    public function testFailuresAreIsolatedAndDoNotExposeRawOutput(): void
    {
        file_put_contents($this->state, 'new');
        $trials = $this->probe()->inspect(true)['trials'];
        self::assertSame('passed', $trials['mjpeg']['status']);
        self::assertSame('empty_output', $trials['libwebp']['reason']);
        self::assertSame('failed', $trials['h264_videotoolbox']['status']);
        self::assertSame(42, $trials['h264_videotoolbox']['exitCode']);
        self::assertStringNotContainsString('private device', json_encode($trials));
        self::assertStringNotContainsString('synthetic bytes', json_encode($trials));
    }

    public function testTimeoutIsNotReportedAsSuccess(): void
    {
        file_put_contents($this->state, 'slow');
        $trial = $this->probe(1.0)->inspect(true)['trials']['mjpeg'];
        self::assertSame('failed', $trial['status']);
        self::assertSame('timeout', $trial['reason']);
    }

    public function testSameVersionDeviceChangeInvalidatesEarlierSuccess(): void
    {
        $probe = $this->probe();
        file_put_contents($this->state, 'available');
        $first = $probe->inspect(true);
        file_put_contents($this->state, 'new');
        $next = $probe->inspect(true);
        self::assertSame($first['version'], $next['version']);
        foreach (['libwebp', 'h264_videotoolbox'] as $name) {
            self::assertSame('passed', $first['trials'][$name]['status']);
            self::assertSame('failed', $next['trials'][$name]['status']);
        }
    }

    public function testHeadersWithoutFrameFailReadback(): void
    {
        file_put_contents($this->state, 'headers');
        $trial = $this->probe()->inspect(true)['trials']['mjpeg'];
        self::assertSame('readback', $trial['stage']);
        self::assertSame('invalid_frame', $trial['reason']);
    }

    public function testInvalidListingIsNotAnEmptyInventory(): void
    {
        file_put_contents($this->state, 'broken');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('filters: unrecognized row');
        $this->probe()->inspect();
    }
}
