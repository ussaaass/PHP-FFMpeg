<?php

namespace Tests\FFMpeg\Unit;

use Experiments\F01\RuntimeProbe;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3).'/experiments/f01/RuntimeProbe.php';

final class RuntimeCapabilitiesExperimentTest extends TestCase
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

    private function probe(float $timeout = 3.0): RuntimeProbe
    {
        return new RuntimeProbe([PHP_BINARY, '-n', dirname(__DIR__, 2).'/fixtures/f01-ffmpeg.php', $this->state], $timeout);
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
