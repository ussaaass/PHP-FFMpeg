<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Driver\FFMpegDriver;
use FFMpeg\Exception\InvalidArgumentException;
use FFMpeg\Exception\RuntimeException;
use FFMpeg\FFMpeg;
use FFMpeg\Media\Audio;
use FFMpeg\Media\Video;
use FFMpeg\Waveform\PeakOptions;
use FFMpeg\Waveform\WaveformPeaks;
use PHPUnit\Framework\TestCase;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Process\Process;

final class WaveformPeaksTest extends TestCase
{
    private const WINDOW_TIMEOUT = 5;

    private TemporaryDirectory $tmp;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || PHP_INT_SIZE < 8) {
            self::markTestSkipped('F08 requires 64-bit PHP and POSIX process pipes.');
        }
        $this->tmp = (new TemporaryDirectory())->create();
    }

    protected function tearDown(): void
    {
        if (isset($this->tmp)) {
            $this->tmp->delete();
        }
    }

    public static function signals(): iterable
    {
        $z = 0;
        $p = 16384;
        yield 'A01 silence' => [[[$z], [$z], [$z], [$z], [$z]], 1];
        yield 'A02 constant positive' => [[[$p], [$p], [$p], [$p], [$p]], 1];
        yield 'A03 constant negative' => [[[-$p], [-$p], [-$p], [-$p], [-$p]], 1];
        yield 'A04 positive impulse' => [[[$z], [$p], [$z], [$z], [$z]], 1];
        yield 'A05 negative impulse' => [[[$z], [-$p], [$z], [$z], [$z]], 1];
        yield 'A06 alternating' => [[[$p], [-$p], [$p], [-$p], [$p]], 1];
        yield 'A07 window start' => [[[$p], [$z], [$z], [$z], [$z]], 1];
        yield 'A08 window end' => [[[$z], [$z], [$z], [$p], [$z]], 1];
        yield 'A09 boundary impulses' => [[[$z], [$z], [$z], [$p], [-$p]], 1];
        yield 'A10 last frame' => [[[$z], [$z], [$z], [$z], [-$p]], 1];
        yield 'A11 mono sine' => [self::tones(1, 257), 1];
        yield 'A12 stereo frequencies and amplitudes' => [self::tones(2, 257), 2];
        yield 'A13 antiphase' => [[[16384,-16384], [8192,-8192], [-32768, 32767], [0,0], [16384,-16384]], 2];
        yield 'A13 exact additive inverses' => [array_map(static fn(array $row) => [$row[0], -$row[0]], self::tones(1, 257)), 2];
        yield 'A14 one silent channel' => [[[16384,0], [0,0], [-16384,0], [0,0], [16384,0]], 2];
        yield 'A15 5.1' => [self::tones(6, 257), 6];
        yield 'A15 unknown layout' => [self::tones(3, 257), 3];
        yield 'A16 below a window' => [[[$z], [$p], [$z]], 1];
        yield 'A17 exact multiple' => [[[$z], [$p], [$z], [$z], [$z], [$p], [$z], [$z]], 1];
        yield 'A18 single-frame tail' => [[[$p], [$p], [$p], [$p], [-$p]], 1];
        yield 'A21 one frame' => [[[32767]], 1];
    }

    /** @dataProvider signals */
    public function testSignal(array $frames, int $channels): void
    {
        $bytes = '';
        foreach ($frames as $frame) {
            $bytes .= pack('v*', ...$frame);
        }
        $path = $this->wav('signal.wav', $bytes, 44100, $channels, 16);
        if ($channels === 6) {
            $known = $this->tmp->path('known.wav');
            $this->command(['ffmpeg', '-v', 'error', '-channel_layout', '5.1', '-i', $path, '-c:a', 'pcm_s16le', $known]);
            $path = $known;
        }
        $media = FFMpeg::create()->open($path);
        self::assertInstanceOf(Audio::class, $media);
        $peaks = $media->waveformPeaks(PeakOptions::frames(4));
        self::assertSame($channels, $peaks->metadata()['channelCount']);
        if ($channels === 6) {
            self::assertSame('5.1', $peaks->metadata()['channelLayout']);
            self::assertSame(['FL', 'FR', 'FC', 'LFE', 'BL', 'BR'], array_column($peaks->metadata()['channels'], 'position'));
        } elseif ($channels === 3) {
            self::assertSame([null, null, null], array_column($peaks->metadata()['channels'], 'position'));
        }
        $result = $peaks->collect();
        foreach (array_chunk($frames, 4) as $i => $chunk) {
            $window = $result['windows'][$i];
            self::assertSame($i * 4, $window->startFrame());
            self::assertSame(count($chunk), $window->frameCount());
            self::assertSame(($i * 4 + count($chunk)) / 44100.0, $window->endSeconds());
            for ($ch = 0; $ch < $channels; ++$ch) {
                $values = array_column($chunk, $ch);
                self::assertSame(min($values) / 32768.0, $window->min()[$ch]);
                self::assertSame(max($values) / 32768.0, $window->max()[$ch]);
            }
        }
        self::assertSame(count($frames), $result['summary']['frames']);
        self::assertSame(count(array_chunk($frames, 4)), $result['summary']['windows']);
    }

    private static function tones(int $channels, int $length): array
    {
        $frames = [];
        for ($frame = 0; $frame < $length; ++$frame) {
            for ($ch = 0; $ch < $channels; ++$ch) {
                $frames[$frame][] = (int) round((12000 - 1000 * $ch) * sin($frame * (0.11 + $ch * 0.06)));
            }
        }

        return $frames;
    }

    public static function resolutions(): iterable
    {
        yield 'A19 44100/7' => [44100, 7, 61];
        yield 'A19 44100/29' => [44100, 29, 61];
        yield 'A19 48000/59' => [48000, 59, 61];
        yield 'A20 96000/100' => [96000, 100, 61];
        yield 'A22 600 seconds' => [8000, 29, 600];
    }

    /** @dataProvider resolutions */
    public function testRationalBoundaryAcrossLongInput(int $rate, int $resolution, int $seconds): void
    {
        $frameCount = $seconds * $rate + 1;
        $pulses = [0, intdiv($rate, $resolution) - 1, intdiv($rate, $resolution), intdiv($frameCount, 2), $frameCount - 1];
        $bytes = str_repeat("\0", 2 * $frameCount);
        $expected = [];
        foreach ($pulses as $frame) {
            $bytes[2 * $frame + 1] = "\x40";
            // Invert the boundary relation, independently of the streaming carry algorithm.
            $expected[intdiv(($frame + 1) * $resolution - 1, $rate)] = 0.5;
        }
        $path = $this->wav('long.wav', $bytes, $rate, 1, 16);
        unset($bytes);
        $stream = WaveformPeaks::open($path, PeakOptions::perSecond($resolution))->windows();
        $worst = 0;
        foreach ($stream as $i => $window) {
            $start = intdiv($i * $rate, $resolution);
            $end = min(intdiv(($i + 1) * $rate, $resolution), $frameCount);
            $worst = max($worst, abs($window->startFrame() - $start));
            self::assertSame($end - $start, $window->frameCount());
            self::assertSame($expected[$i] ?? 0.0, $window->max()[0]);
        }
        self::assertSame(0, $worst);
        self::assertSame(['complete' => true, 'frames' => $frameCount, 'windows' => $seconds * $resolution + 1,
            'pcmBytes' => $frameCount * 8], $stream->getReturn());
    }

    public static function formats(): iterable
    {
        yield 'WAV 16' => ['wav', 'pcm_s16le', false];
        yield 'WAV 24' => ['wav', 'pcm_s24le', false];
        yield 'WAV 32' => ['wav', 'pcm_s32le', false];
        yield 'WAV float' => ['wav', 'pcm_f32le', false];
        yield 'FLAC' => ['flac', 'flac', false];
        yield 'MP3' => ['mp3', 'libmp3lame', true];
        yield 'AAC M4A' => ['m4a', 'aac', true];
        yield 'Opus' => ['opus', 'libopus', true];
        yield 'MP4 audio and video' => ['mp4', 'aac', true];
        yield 'MKV multiple audio streams' => ['mkv', 'pcm_s16le', false];
    }

    /** @dataProvider formats */
    public function testFormatAgainstIndependentReference(string $format, string $codec, bool $lossy): void
    {
        $raw = self::tones(2, 4801);
        $data = '';
        foreach ($raw as $frame) {
            $data .= pack('v*', ...$frame);
        }
        $input = $this->wav('raw.wav', $data, 48000, 2, 16);
        $target = $this->tmp->path('encoded.'.$format);
        $args = ['ffmpeg', '-v', 'error', '-i', $input];
        $video = in_array($format, ['mp4', 'mkv'], true);
        if ($video) {
            $args = [...$args, '-f', 'lavfi', '-i', 'color=s=32x32:r=10:d=0.3'];
        }
        if ($format === 'mkv') {
            // The second track differs in both channel count and level.
            $raw = array_map(static fn(array $frame): array => [intdiv($frame[0], 2)], $raw);
            $mono = $this->wav('second.wav', pack('v*', ...array_column($raw, 0)), 48000, 1, 16);
            $args = [...$args, '-i', $mono];
        }
        if ($video) {
            $args = [...$args, '-map', '1:v', '-map', '0:a', '-c:v', 'mpeg4'];
        }
        if ($format === 'mkv') {
            $args = [...$args, '-map', '2:a'];
        }
        $availability = $this->command(['ffmpeg', '-hide_banner', '-encoders']);
        if (!preg_match('/^\s*A\S*\s+'.preg_quote($codec, '/').'\s/m', $availability)) {
            self::markTestSkipped('FFmpeg does not provide encoder '.$codec);
        }
        $this->command([...$args, '-c:a', $codec, $target]);
        $media = FFMpeg::create()->open($target);
        self::assertInstanceOf($video ? Video::class : Audio::class, $media);
        $track = $format === 'mkv' ? 2 : ($video ? 1 : 0);
        $peaks = $media->waveformPeaks(PeakOptions::frames(137, $track));
        self::assertSame($track, $peaks->metadata()['streamIndex']);
        $count = $peaks->metadata()['channelCount'];
        if ($lossy) {
            // Independently decode to a different scalar format and compare via a batch reference.
            $decoded = $this->command(['ffmpeg', '-v', 'error', '-i', $target, '-map', '0:'.$track, '-c:a', 'pcm_f32le', '-f', 'f32le', '-']);
            $scalars = array_map(static fn(float $value): float => $value * 32768, array_values(unpack('g*', $decoded)));
            $raw = array_chunk($scalars, $count);
        } elseif ($format === 'mkv') {
            self::assertSame(1, $count);
            self::assertSame(1, $media->waveformPeaks()->metadata()['streamIndex']);
        }
        $stream = $peaks->windows();
        $expectedWindows = array_chunk($raw, 137);
        foreach ($stream as $i => $window) {
            $group = $expectedWindows[$i];
            self::assertSame(count($group), $window->frameCount());
            for ($ch = 0; $ch < $count; ++$ch) {
                $values = array_column($group, $ch);
                self::assertEqualsWithDelta(min($values) / 32768, $window->min()[$ch], $lossy ? 1e-7 : 0.0);
                self::assertEqualsWithDelta(max($values) / 32768, $window->max()[$ch], $lossy ? 1e-7 : 0.0);
            }
        }
        self::assertSame(count($raw), $stream->getReturn()['frames']);
    }

    public function testFloatOversAndFullPrecisionInteger(): void
    {
        $float = $this->wav('float.wav', pack('g*', -1.25, 1.35), 48000, 1, 32, 3);
        $int = $this->wav('int.wav', pack('V*', 0x80000000, 0x7fffffff), 48000, 1, 32);
        $floats = WaveformPeaks::open($float)->collect()['windows'][0];
        self::assertSame([-1.25], $floats->min());
        self::assertEqualsWithDelta(1.35, $floats->max()[0], 1e-7);
        $ints = WaveformPeaks::open($int)->collect()['windows'][0];
        self::assertSame([-1.0], $ints->min());
        self::assertSame([2147483647 / 2147483648], $ints->max());
    }

    public function testImageApiRemainsSeparate(): void
    {
        $path = $this->wav('image.wav', str_repeat(pack('v*', 16384, 0, -16384, 0), 12000), 48000, 1, 16);
        $media = FFMpeg::create()->open($path);
        $image = $this->tmp->path('wave.png');
        $media->waveform(64, 32, ['#FFFFFF'])->save($image);
        self::assertSame([64, 32], array_slice(getimagesize($image), 0, 2));
        self::assertSame(48000, $media->waveformPeaks()->collect()['summary']['frames']);
    }

    public function testVideoWithoutAudioAndInvalidTrack(): void
    {
        $path = $this->tmp->path('silent.mp4');
        $this->command(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'color=s=32x32:d=0.1', '-c:v', 'mpeg4', $path]);
        try {
            FFMpeg::create()->open($path)->waveformPeaks();
            self::fail('A24 video without audio accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('No audio stream', $e->getMessage());
        }
        $path = $this->wav('audio.wav', pack('v', 100), 8000, 1, 16);
        $this->expectException(InvalidArgumentException::class);
        WaveformPeaks::open($path, PeakOptions::frames(1, 1));
    }

    public function testUnreadableOrMissingFile(): void
    {
        $path = $this->tmp->path('unreadable.wav');
        file_put_contents($path, 'audio');
        chmod($path, 0000);
        if (!is_readable($path)) {
            try {
                WaveformPeaks::open($path);
                self::fail('Unreadable file was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('readable', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        WaveformPeaks::open($this->tmp->path('absent.wav'));
    }

    public function testCorruptInputIsAProbeFailure(): void
    {
        $path = $this->tmp->path('corrupt.wav');
        file_put_contents($path, 'this is not a media file');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('probe failed');
        WaveformPeaks::open($path);
    }

    public function testTruncatedWavIsADecodeFailure(): void
    {
        $path = $this->wav('truncated.wav', str_repeat(pack('v', 20), 24000), 48000, 1, 16);
        $handle = fopen($path, 'r+');
        ftruncate($handle, filesize($path) - 1);
        fclose($handle);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('decode failed');
        WaveformPeaks::open($path)->collect();
    }

    public function testNestedRepeatedAndReleasedIterators(): void
    {
        $path = $this->wav('long.wav', str_repeat(pack('v', 16384), 8 * 8000), 8000, 1, 16);
        $peaks = WaveformPeaks::open($path, PeakOptions::frames(47));
        $a = $peaks->windows();
        $b = $peaks->windows();
        self::assertSame(0, $a->current()->index());
        self::assertSame(0, $b->current()->index());
        $a->next();
        self::assertSame(1, $a->current()->index());
        self::assertSame(0, $b->current()->index());
        unset($a, $b);
        self::assertSame(64000, $peaks->consume(static fn() => true)['frames']);
    }

    public function testEarlyStopAndConsumerExceptionReapTheDecoder(): void
    {
        $peaks = $this->scriptedDecoder('hold');
        self::assertNull($peaks->consume(static fn() => false));
        $this->assertReaped();
        $failure = new \LogicException('A28');
        try {
            $peaks->consume(static function () use ($failure) { throw $failure; });
            self::fail('Consumer exception was swallowed');
        } catch (\LogicException $e) {
            self::assertSame($failure, $e);
        }
        $this->assertReaped();
        $windows = $peaks->windows();
        self::assertSame(0, $windows->current()->index());
        unset($windows);
        $this->assertReaped();
    }

    public function testNonzeroExitAfterPartialDeliveryAndStderrFlood(): void
    {
        $peaks = $this->scriptedDecoder('fail');
        $delivered = [];
        try {
            $peaks->consume(static function ($window) use (&$delivered) { $delivered[] = $window->frameCount(); });
            self::fail('A29 incorrectly completed');
        } catch (RuntimeException $e) {
            self::assertSame([4, 4], $delivered, (string) $e);
            self::assertStringContainsString('exit 41', $e->getMessage());
            self::assertStringContainsString('final decoder error', $e->getMessage());
            self::assertLessThan(8300, strlen($e->getMessage()));
        }
        $this->assertReaped();
    }

    public function testTimeoutAndExecutableDisappearance(): void
    {
        $peaks = $this->scriptedDecoder('hold', 3.0);
        $seen = [];
        $started = hrtime(true);
        try {
            $peaks->consume(static function ($window) use (&$seen): bool {
                $seen[] = $window->frameCount();

                return true;
            });
            self::fail('A30 failed to time out');
        } catch (RuntimeException $e) {
            $elapsed = (hrtime(true) - $started) / 1e9;
            $context = $this->decodeContext($e, 'holding stdout open', $seen, $elapsed);
            $this->assertReaped($context);
            self::assertSame([4, 4], $seen, $context);
            self::assertStringContainsString('decode timed out', $e->getMessage(), $context);
            self::assertLessThan(5.0, $elapsed, $context);
        }
        self::assertTrue(unlink($this->tmp->path('decoder.sh')));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/(?:Unable to start waveform decode|Waveform decode failed)/');
        $peaks->collect();
    }

    public function testRealDecoderIsReapedWhenConsumerStops(): void
    {
        $path = $this->wav('long.wav', str_repeat(pack('v', 16384), 60 * 8000), 8000, 1, 16);
        $peaks = $this->trackedDecoder($path, PeakOptions::frames(20));
        self::assertNull($peaks->consume(static function ($window) {
            self::assertSame([0.5], $window->max());
            return false;
        }));
        $this->assertReaped();
    }

    public static function delayedWindows(): iterable
    {
        yield 'T01 single full' => [PeakOptions::frames(8000, timeoutSeconds: self::WINDOW_TIMEOUT), [8000], false];
        yield 'T02 single tail' => [PeakOptions::frames(8001, timeoutSeconds: self::WINDOW_TIMEOUT), [8000], false];
        yield 'T03 multiple full then tail' => [PeakOptions::frames(3000, timeoutSeconds: self::WINDOW_TIMEOUT), [3000, 3000, 2000], false];
        yield 'T04 direct tail resume' => [PeakOptions::frames(5000, timeoutSeconds: self::WINDOW_TIMEOUT), [5000, 3000], true];
        yield 'T05 consume last tail' => [PeakOptions::frames(6000, timeoutSeconds: self::WINDOW_TIMEOUT), [6000, 2000], false];
        yield 'T09 exact time division' => [PeakOptions::perSecond(2, timeoutSeconds: self::WINDOW_TIMEOUT), [4000, 4000], false];
    }

    /** @dataProvider delayedWindows */
    public function testResumeAfterDeadline(PeakOptions $options, array $expected, bool $direct): void
    {
        $peaks = $this->trackedDecoder($this->wav('deadline.wav', str_repeat(pack('v', 42), 8000), 8000, 1, 16), $options);
        $seen = [];
        $started = hrtime(true);
        $first = $pause = $resume = null;
        $budget = (int) ($options->timeoutSeconds() * 1e9);
        $visit = static function ($window) use (&$seen, $expected, &$first, &$pause, &$resume, $budget): bool {
            $first ??= hrtime(true);
            self::assertSame(count($seen), $window->index());
            $seen[] = $window->frameCount();
            if ($seen === $expected) {
                $pause = hrtime(true);
                // The first yield is an upper bound on decoder start. Wait only for the remaining interval.
                while (($remaining = $first + $budget - hrtime(true)) > 0) {
                    time_nanosleep(intdiv($remaining, 1000000000), $remaining % 1000000000);
                }
                $resume = hrtime(true);
            }

            return true;
        };
        try {
            if ($direct) {
                $iterator = $peaks->windows();
                foreach ($iterator as $window) {
                    $visit($window);
                }
            } else {
                $peaks->consume($visit);
            }
            self::fail('The last window resumed after the deadline. Windows: '.json_encode($seen));
        } catch (RuntimeException $error) {
            $stage = $first === null ? 'before first window' : ($resume === null ? 'delivering' : 'resumed');
            $context = $this->decodeContext($error, $stage, $seen, (hrtime(true) - $started) / 1e9);
            $this->assertReaped($context);
            self::assertSame($expected, $seen, $context);
            self::assertSame('Waveform decode timed out.', $error->getMessage(), $context);
            self::assertNotNull($resume, $context);
            self::assertLessThan($budget, $pause - $started, $context);
            self::assertGreaterThanOrEqual($budget, $resume - $first, $context);
        }
    }

    public function testTailCompletionStopAndException(): void
    {
        $path = $this->wav('tail.wav', str_repeat(pack('v', 42), 3), 8000, 1, 16);
        $peaks = $this->trackedDecoder($path, PeakOptions::frames(4));
        $seen = [];
        $visit = static function ($window) use (&$seen): void {
            $seen[] = [$window->index(), $window->frameCount()];
        };
        self::assertSame(['complete' => true, 'frames' => 3, 'windows' => 1, 'pcmBytes' => 24], $peaks->consume($visit));
        self::assertSame([[0, 3]], $seen);
        self::assertNull($peaks->consume(static function ($window) use ($visit) {
            $visit($window);
            return false;
        }));
        self::assertSame([[0, 3], [0, 3]], $seen);
        $failure = new class extends \Exception {};
        try {
            $peaks->consume(static function ($window) use ($visit, $failure) {
                $visit($window);
                throw $failure;
            });
            self::fail('Expected the original consumer exception.');
        } catch (\Exception $error) {
            self::assertSame($failure, $error);
            self::assertSame([[0, 3], [0, 3], [0, 3]], $seen);
            $this->assertReaped();
        }
    }

    private function trackedDecoder(string $path, PeakOptions $options): WaveformPeaks
    {
        $real = FFMpegDriver::create()->getProcessBuilderFactory()->getBinary();
        $bin = $this->tmp->path('ffmpeg-wrapper.sh');
        file_put_contents($bin, "#!/bin/sh\nprintf '%s' \"$$\" > ".escapeshellarg($this->tmp->path('pid.txt'))
            ."\nexec ".escapeshellarg($real).' "$@"'."\n");
        chmod($bin, 0700);
        return WaveformPeaks::open($path, $options, FFMpegDriver::create(null, ['ffmpeg.binaries' => $bin]));
    }

    public function testStreamingMemoryDoesNotScaleWithDecodedBytes(): void
    {
        $measure = dirname(__DIR__, 3).'/experiments/f08/measure.php';
        $peaks = [];
        foreach ([10, 600] as $duration) {
            $path = $this->wav('memory.wav', str_repeat(pack('v*', 16384, -16384), $duration * 8000), 8000, 2, 16);
            $report = json_decode($this->command([PHP_BINARY, $measure, $path, '100', 'stream']), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($duration * 8000 * 16, $report['pcmBytes']);
            $peaks[] = $report['phpPeakBytes'];
        }
        self::assertLessThanOrEqual($peaks[0] + 2 * 1024 * 1024, $peaks[1]);
    }

    private function scriptedDecoder(string $mode, float $timeout = 5.0): WaveformPeaks
    {
        $path = $this->wav('source.wav', pack('v', 42), 8000, 1, 16);
        $bin = $this->tmp->path('decoder.sh');
        $fixture = <<<'PHP'
<?php
file_put_contents($argv[1], (string) getmypid());
if ($argv[2] === 'fail') {
    for ($i = 0; $i < 32; ++$i) {
        fwrite(STDERR, str_repeat('x', 65536));
    }
    fwrite(STDOUT, pack('e*', ...array_fill(0, 9, 0.5)));
    fwrite(STDERR, 'final decoder error');
    exit(41);
}
fwrite(STDOUT, pack('e*', ...array_fill(0, 8, 0.5)));
fflush(STDOUT);
sleep(20);
PHP;
        $script = $this->tmp->path('child.php');
        file_put_contents($script, $fixture);
        file_put_contents($bin, "#!/bin/sh\nexec ".implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-n', $script, $this->tmp->path('pid.txt'), $mode]))."\n");
        chmod($bin, 0700);

        return WaveformPeaks::open($path, PeakOptions::frames(4, timeoutSeconds: $timeout), FFMpegDriver::create(null, ['ffmpeg.binaries' => $bin]));
    }

    private function decodeContext(RuntimeException $error, string $stage, array $seen, float $elapsed): string
    {
        return sprintf('%s: %s; stage=%s elapsed=%.3fs windows=%s pidFile=%s', get_class($error),
            $error->getMessage(), $stage, $elapsed, json_encode($seen), is_file($this->tmp->path('pid.txt')) ? 'present' : 'missing');
    }

    private function assertReaped(string $context = ''): void
    {
        $path = $this->tmp->path('pid.txt');
        self::assertFileExists($path, $context);
        $contents = file_get_contents($path);
        self::assertIsString($contents, $context);
        $pid = trim($contents);
        self::assertMatchesRegularExpression('/^[1-9]\d*$/', $pid, $context);
        $ps = new Process(['ps', '-p', $pid, '-o', 'pid=']);
        self::assertSame(1, $ps->run(), $context);
        self::assertSame('', trim($ps->getOutput()), $context);
        self::assertSame('', trim($ps->getErrorOutput()), $context);
        self::assertTrue(unlink($path), $context);
    }

    private function wav(string $name, string $data, int $rate, int $channels, int $bits, int $format = 1): string
    {
        $path = $this->tmp->path($name);
        $align = $channels * intdiv($bits, 8);
        file_put_contents($path, 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv',
            16, $format, $channels, $rate, $rate * $align, $align, $bits).'data'.pack('V', strlen($data)).$data);

        return $path;
    }

    private function command(array $command): string
    {
        return (new Process($command))->mustRun()->getOutput();
    }
}
