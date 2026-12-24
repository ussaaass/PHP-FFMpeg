<?php

namespace Tests\FFMpeg\Functional;

use FFMpeg\Capabilities\FFMpegCapabilities;
use FFMpeg\Capabilities\CpuCapacity;
use PHPUnit\Framework\TestCase;

final class FFMpegCapabilitiesTest extends TestCase
{
    public function testRealFfmpegInventoryAndJpegReadback(): void
    {
        $report = (new FFMpegCapabilities())->inspect(true);
        self::assertContains('mjpeg', $report['encoders']);
        self::assertContains('mjpeg', $report['decoders']);
        self::assertContains('testsrc2', $report['filters']);
        self::assertSame('passed', $report['trials']['mjpeg']['status'], json_encode($report['trials']));
        self::assertGreaterThan(0, $report['trials']['mjpeg']['bytes']);
        if (in_array('libwebp', $report['encoders'], true) && in_array('webp', $report['decoders'], true)) {
            self::assertSame('passed', $report['trials']['libwebp']['status'], json_encode($report['trials']));
        }
    }

    public function testVisibleCpuLimits(): void
    {
        if (!in_array(PHP_OS_FAMILY, ['Linux', 'Darwin'], true)) self::markTestSkipped('Linux or macOS required.');
        $cpu = (new CpuCapacity())->inspect();
        self::assertGreaterThan(0, $cpu['logical']);
        if ($cpu['physical'] !== null) {
            self::assertGreaterThan(0, $cpu['physical']);
            self::assertLessThanOrEqual($cpu['logical'], $cpu['physical']);
        }
        if (PHP_OS_FAMILY === 'Linux') {
            self::assertGreaterThan(0, $cpu['affinity']);
            if ($cpu['quota'] !== null) self::assertGreaterThan(0, $cpu['quota']);
        }
    }
}
