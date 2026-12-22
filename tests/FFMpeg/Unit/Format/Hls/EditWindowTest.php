<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Format\Hls;

use FFMpeg\Format\Hls\Vod\EditWindow;
use PHPUnit\Framework\TestCase;

final class EditWindowTest extends TestCase
{
    private const AUDIO = [
        ['presentationStartTicks' => 0, 'presentationEndTicks' => 2048],
        ['presentationStartTicks' => 2048, 'presentationEndTicks' => 4096],
    ];

    public function testEditAndPrimingDescribeOneTrim(): void
    {
        foreach ([pack('N8', 0, 2, 200, -1, 65536, 50, 1024, 65536),
            pack('N2J2NJ2N', 0x1000000, 2, 200, -1, 65536, 50, 1024, 65536)] as $edit) {
            $result = (new EditWindow($edit, 1000, 48000))->map(self::AUDIO, 2400, 1024);
            self::assertSame([9600, 10624], array_column($result['segments'], 'presentationStartTicks'));
            self::assertSame([1024, 1376], array_column($result['segments'], 'durationTicks'));
            self::assertSame(672, $result['paddingTicks']);
            self::assertSame(12000, $result['endTicks']);
        }
    }

    public function testSchemaOneRejectsUnrepresentablePlaybackOrigins(): void
    {
        $video = new EditWindow(pack('N5', 0, 1, 0, 1024, 65536), 1000, 12800);
        $video->checkPlaybackOrigin(false, 1024);
        $delay = new EditWindow(pack('N8', 0, 2, 200, -1, 65536, 0, 1024, 65536), 1000, 12800);
        foreach ([[$delay, false, 1024], [$video, true, 0], [new EditWindow(null, 1000, 12800), false, 1024]] as [$edit, $audio, $first]) {
            try {
                $edit->checkPlaybackOrigin($audio, $first);
                self::fail('Unsupported playback origin accepted.');
            } catch (\UnexpectedValueException $error) {
                self::assertStringContainsString('playback edit', $error->getMessage());
            }
        }
    }

    public function testRejectsUnsupportedOrContradictoryEdits(): void
    {
        foreach (['', pack('N2', 0, 1), pack('N5', 0, 1, 0, -2, 65536), pack('N5', 0, 1, 0, 1024, 0),
            pack('N5', 0, 1, 0, 1023, 65536), pack('N5', 0, 1, 49, 1024, 65536),
            pack('N8', 0, 2, 1, 0, 65536, 50, 1024, 65536), pack('N2J2N', 0x1000000, 1, PHP_INT_MAX, 1024, 65536)] as $edit) {
            try {
                (new EditWindow($edit, 1000, 48000))->map(self::AUDIO, 2400, 1024);
                self::fail('Invalid edit accepted.');
            } catch (\UnexpectedValueException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
        $this->expectException(\UnexpectedValueException::class);
        new EditWindow(pack('N5', 0, 1, 1, 0, 65536), 1000, 44100);
    }
}
