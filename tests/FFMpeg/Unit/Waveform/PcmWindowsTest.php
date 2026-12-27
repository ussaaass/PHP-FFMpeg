<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Waveform;

use FFMpeg\Exception\InvalidArgumentException;
use FFMpeg\Exception\RuntimeException;
use FFMpeg\Waveform\PcmWindows;
use FFMpeg\Waveform\PeakOptions;
use PHPUnit\Framework\TestCase;

final class PcmWindowsTest extends TestCase
{
    public function testEverySplitOfAnInterleavedStream(): void
    {
        $bytes = pack('e*', 0.25, -0.25, -1.25, 1.25, 0.75, -0.75);
        for ($split = 0; $split <= strlen($bytes); ++$split) {
            $pcm = new PcmWindows(48000, 2, 2, 1);
            $windows = [];
            foreach ([substr($bytes, 0, $split), substr($bytes, $split)] as $part) {
                foreach ($pcm->push($part) as $window) {
                    $windows[] = $window;
                }
            }
            self::assertCount(1, $windows);
            self::assertSame([-1.25, -0.25], $windows[0]->min());
            self::assertSame([0.25, 1.25], $windows[0]->max());
            $tail = $pcm->finish();
            self::assertSame(2, $tail->startFrame());
            self::assertSame(1, $tail->frameCount());
            self::assertSame([0.75, -0.75], $tail->min());
            self::assertSame($tail->min(), $tail->max());
        }
    }

    public function testIncompleteInterleavedFrameIsAnError(): void
    {
        $pcm = new PcmWindows(48000, 2, 3, 1);
        self::assertSame([], iterator_to_array($pcm->push(pack('e*', 0.5, 0.5, 0.5))));
        $this->expectException(RuntimeException::class);
        $pcm->finish();
    }

    public function testNonfiniteSamplesAreRejected(): void
    {
        foreach ([INF, -INF, NAN] as $value) {
            $pcm = new PcmWindows(48000, 1, 2, 1);
            try {
                iterator_to_array($pcm->push(pack('e*', $value, 0.5)));
                self::fail('Nonfinite sample was accepted');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('nonfinite', $e->getMessage());
            }
        }
    }

    public function testResolutionMayNotExceedSampleRate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PeakOptions::perSecond(44101)->windowRatio(44100);
    }
}
