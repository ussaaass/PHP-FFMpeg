<?php

namespace Tests\FFMpeg\Functional;

use Experiments\F01\RuntimeProbe;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3).'/experiments/f01/RuntimeProbe.php';

final class RuntimeCapabilitiesExperimentTest extends TestCase
{
    public function testRealFfmpegInventoryAndJpegReadback(): void
    {
        $report = (new RuntimeProbe())->inspect(true);
        self::assertContains('mjpeg', $report['encoders']);
        self::assertContains('mjpeg', $report['decoders']);
        self::assertContains('testsrc2', $report['filters']);
        self::assertSame('passed', $report['trials']['mjpeg']['status'], json_encode($report['trials']));
        self::assertGreaterThan(0, $report['trials']['mjpeg']['bytes']);
    }
}
