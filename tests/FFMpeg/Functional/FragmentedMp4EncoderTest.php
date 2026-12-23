<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Format\Hls\Vod\{DeliverySink, Fmp4Timeline, FragmentedMp4Encoder, FragmentProbe, PackagingSession, ReleasePlan, VodPackager};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class FragmentedMp4EncoderTest extends TestCase
{
    private const ARGS = ['-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25', '-t', '3.56',
        '-c:v', 'libx264', '-profile:v', 'baseline', '-g', '80', '-sc_threshold', '0', '-video_track_timescale', '12800'];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') self::markTestSkipped('POSIX pipes required.');
    }

    private function session(DeliverySink $sink, int $timescale = 12800, ?VodPackager $packager = null): PackagingSession
    {
        $plan = new ReleasePlan('pipe', ['v' => ['codec' => $packager ? 'avc1.4d401e' : 'avc1.42c01e', 'resolution' => '320x180',
            'timescale' => $timescale, 'bandwidth' => 500000]], 'single', true);
        return ($packager ?? new VodPackager())->openClear($plan, $sink);
    }

    private function concurrentSession(DeliverySink $sink): PackagingSession
    {
        $plan = new ReleasePlan('pipes', [
            'v' => ['codec' => 'avc1.4d401e', 'resolution' => '320x180', 'timescale' => 12800, 'bandwidth' => 500000],
            'h' => ['codec' => 'hvc1.1.6.L93.90', 'resolution' => '640x360', 'timescale' => 12800, 'bandwidth' => 900000],
            'a' => ['codec' => 'mp4a.40.2', 'timescale' => 44100, 'channels' => 1, 'language' => 'en',
                'name' => 'English', 'default' => true, 'bandwidth' => 128000],
        ], 'single', true);
        return (new VodPackager(nativeTiming: true))->openClear($plan, $sink);
    }

    public function testConcurrentCodecsAndAudio(): void
    {
        $jobs = [
            'v' => ['arguments' => array_merge(self::ARGS, ['-profile:v', 'main', '-level', '3.0', '-bf', '2']),
                'expectedTicks' => 45568, 'firstSequence' => 70000],
            'h' => ['arguments' => ['-f', 'lavfi', '-i', 'testsrc2=size=640x360:rate=25', '-t', '3.56', '-c:v', 'libx265',
                '-preset', 'ultrafast', '-tag:v', 'hvc1', '-g', '80', '-video_track_timescale', '12800',
                '-x265-params', 'bframes=2:scenecut=0:open-gop=0:level-idc=3.1'], 'expectedTicks' => 45568],
            'a' => ['arguments' => ['-f', 'lavfi', '-i', 'sine=sample_rate=44100', '-t', '3.56', '-c:a', 'aac',
                '-frag_duration', '2000000'], 'expectedTicks' => 156996, 'primingSamples' => 1024],
        ];
        $sink = $this->createMock(DeliverySink::class);
        $objects = [];
        $sink->expects(self::exactly(11))->method('ready')->willReturn(false, false, true, true, true, true, true, true, true, true, true);
        $sink->expects(self::never())->method('abort');
        $sink->expects(self::exactly(9))->method('write')->willReturnCallback(static function ($id, $offset, $bytes) use (&$objects) {
            $objects[$id] ??= '';
            self::assertSame(strlen($objects[$id]), $offset);
            $objects[$id] .= $bytes;
        });
        $sink->method('receipts')->willReturnCallback(static function () use (&$objects) {
            return array_map(static fn ($bytes) => ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $objects);
        });
        $session = $this->concurrentSession($sink);
        $waits = 0;
        $peak = (new FragmentedMp4Encoder(2097152, 15))->runConcurrent($session, $jobs, null,
            static function () use (&$waits) { ++$waits; });
        self::assertSame(2, $waits);
        self::assertGreaterThan(0, $peak);
        self::assertLessThanOrEqual(2097152, $peak);
        $tracks = $session->finish(0, true)['index']->tracks();
        self::assertSame([70000, 70001], array_column($tracks['v']['segments'], 'sequence'));
        foreach (['h', 'v'] as $id) self::assertSame([40960, 4608], array_column($tracks[$id]['segments'], 'durationTicks'));
        self::assertSame(158020, $tracks['a']['packetTicks']);
        self::assertSame(0, $tracks['a']['paddingSamples']);
    }

    public function testConcurrentShortAacTailRequiresExactEvidence(): void
    {
        $args = ['-f', 'lavfi', '-i', 'sine=sample_rate=48000', '-t', '3.56', '-c:a', 'aac', '-frag_duration', '3200000'];
        $plan = new ReleasePlan('pipes', ['a' => ['codec' => 'mp4a.40.2', 'timescale' => 48000, 'channels' => 1,
            'language' => 'en', 'name' => 'English', 'default' => true, 'bandwidth' => 128000]], 'single', true);
        foreach ([false, true] as $native) {
            foreach ([170879, 170880, 170881] as $ticks) {
                $sink = $this->createMock(DeliverySink::class);
                $sink->method('ready')->willReturn(true);
                $sink->expects(self::exactly(3))->method('write');
                $sink->expects(self::exactly($ticks === 170880 ? 1 : 0))->method('seal');
                $sink->expects(self::once())->method('abort');
                $session = (new VodPackager(nativeTiming: $native))->openClear($plan, $sink);
                try {
                    (new FragmentedMp4Encoder(1048576, 10))->runConcurrent($session, [
                        'a' => ['arguments' => $args, 'expectedTicks' => $ticks, 'primingSamples' => 1024],
                    ]);
                    self::assertSame(170880, $ticks);
                } catch (\UnexpectedValueException $error) {
                    self::assertNotSame(170880, $ticks, $error->getMessage());
                } finally {
                    $session->abort();
                }
            }
        }
    }

    public function testLegacyAacProbeRequiresMatchingContainerPackets(): void
    {
        $bytes = $this->pipeFixture(['-f', 'lavfi', '-i', 'sine=sample_rate=48000', '-t', '0.04', '-c:a', 'aac']);
        $start = strpos($bytes, 'moof') - 4;
        $track = ['codec' => 'mp4a.40.2', 'timescale' => 48000, 'channels' => 1];
        $stream = ['codec_tag_string' => 'mp4a', 'time_base' => '1/48000', 'profile' => 'LC', 'sample_rate' => '48000', 'channels' => 1];
        $packets = [['pts' => 0, 'dts' => 0, 'flags' => 'K__'], ['pts' => 1024, 'dts' => 1024, 'duration' => 1024],
            ['pts' => 2048, 'dts' => 2048, 'duration' => 1024]];
        $probe = tempnam(sys_get_temp_dir(), 'vod-aac-');
        try {
            chmod($probe, 0700);
            foreach (['valid', 'discontinuity', 'duration', 'missing'] as $case) {
                $reported = $packets;
                if ($case === 'discontinuity') ++$reported[1]['pts'];
                if ($case === 'duration') --$reported[1]['duration'];
                if ($case === 'missing') array_pop($reported);
                $json = json_encode(['streams' => [$stream], 'packets' => $reported], JSON_THROW_ON_ERROR);
                file_put_contents($probe, "#!/bin/sh\ncat >/dev/null\necho ".escapeshellarg($json)."\n");
                try {
                    $ticks = (new FragmentProbe($probe))->check(substr($bytes, $start), $track, 0, null, init: substr($bytes, 0, $start));
                    self::assertSame('valid', $case);
                    self::assertSame(2944, $ticks);
                } catch (\UnexpectedValueException $error) {
                    self::assertNotSame('valid', $case, $error->getMessage());
                }
            }
        } finally {
            unlink($probe);
        }
    }

    public function testConcurrentFailureReapsAllPipes(): void
    {
        if (!function_exists('posix_kill')) self::markTestSkipped('POSIX process inspection unavailable.');
        $binary = tempnam(sys_get_temp_dir(), 'vod-pipes-');
        try {
            file_put_contents($binary, <<<'SH'
#!/bin/sh
echo $$ > "$4"
if [ "$5" = budget ]; then printf '\000\000\000\100ftyp'; fi
if [ "$5" = exit ]; then while [ ! -s "$6" ]; do :; done; exit 7; fi
exec sleep 30
SH);
            chmod($binary, 0700);
            foreach (['budget' => 'budget exceeded', 'cancel' => 'cancelled', 'timeout' => 'timed out', 'exit' => 'unsuccessfully'] as $mode => $reason) {
                $files = [tmpfile(), tmpfile()];
                $paths = array_map(static fn ($file) => stream_get_meta_data($file)['uri'], $files);
                $sink = $this->createMock(DeliverySink::class);
                $sink->expects(self::never())->method('write');
                $sink->expects(self::never())->method('receipts');
                $sink->expects(self::once())->method('abort');
                $jobs = ['v' => ['arguments' => [$paths[0], $mode, $paths[1]], 'expectedTicks' => 1],
                    'h' => ['arguments' => [$paths[1], $mode === 'exit' ? 'silent' : $mode], 'expectedTicks' => 1]];
                try {
                    (new FragmentedMp4Encoder(100, $mode === 'timeout' ? 0.5 : 5, $binary))->runConcurrent(
                        $this->concurrentSession($sink), $jobs, static fn () => $mode === 'cancel'
                            && (int) file_get_contents($paths[0]) > 1 && (int) file_get_contents($paths[1]) > 1);
                    self::fail('Unexpected pipe success.');
                } catch (\RuntimeException|\LengthException $error) {
                    // EOF can arrive before proc_get_status reports the failed child.
                    if ($mode === 'exit') self::assertMatchesRegularExpression('/unsuccessfully|unsupported fMP4 box: ftyp/', $error->getMessage());
                    else self::assertStringContainsString($reason, $error->getMessage());
                }
                foreach ($paths as $path) {
                    $pid = (int) file_get_contents($path);
                    self::assertGreaterThan(1, $pid);
                    self::assertFalse(posix_kill($pid, 0));
                }
                foreach ($files as $file) fclose($file);
            }
        } finally {
            unlink($binary);
        }
    }

    public function testBackpressureAndPartialTail(): void
    {
        $fractional = ['-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=30000/1001', '-frames:v', '71',
            '-c:v', 'libx264', '-profile:v', 'baseline', '-g', '60', '-sc_threshold', '0', '-video_track_timescale', '30000'];
        foreach ([[self::ARGS, 12800, [40960, 4608]], [$fractional, 30000, [60060, 11011]]] as [$args, $scale, $ticks]) {
            $manual = $this->encodeVideo($args, $scale, $ticks, false);
            $automatic = $this->encodeVideo($args, $scale, $ticks, true);
            self::assertSame($manual, $automatic);
        }
    }

    public function testNativeVideoUsesTwoProbesAndMapsBFrames(): void
    {
        $probe = tempnam(sys_get_temp_dir(), 'vod-probe-');
        $counter = tmpfile();
        try {
            $path = escapeshellarg(stream_get_meta_data($counter)['uri']);
            file_put_contents($probe, "#!/bin/sh\necho x >> $path\nexec ffprobe \"\$@\"\n");
            chmod($probe, 0700);
            $args = array_merge(self::ARGS, ['-profile:v', 'main', '-level', '3.0', '-bf', '2']);
            [$index] = $this->encodeVideo($args, 12800, [40960, 4608], true, new VodPackager($probe, true));
            self::assertSame("x\nx\n", stream_get_contents($counter));
            self::assertSame([0, 40960], array_column($index['tracks']['v']['segments'], 'presentationStartTicks'));
        } finally {
            fclose($counter);
            unlink($probe);
        }
    }

    private function encodeVideo(array $args, int $scale, array $ticks, bool $automatic, ?VodPackager $packager = null): array
    {
        $sink = $this->createMock(DeliverySink::class);
        $sink->expects(self::exactly(5))->method('ready')->willReturn(true, false, false, true, true);
        $sink->expects(self::never())->method('abort');
        $bytes = '';
        $sink->expects(self::exactly(3))->method('write')->willReturnCallback(static function ($id, $offset, $data) use (&$bytes) {
            self::assertSame(strlen($bytes), $offset);
            $bytes .= $data;
        });
        $sink->method('receipts')->willReturnCallback(static function () use (&$bytes) {
            return ['pipe/v/0.m4s' => ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]];
        });
        $session = $this->session($sink, $scale, $packager);
        $waits = 0;
        $wait = static function () use (&$waits) { ++$waits; };
        $encoder = new FragmentedMp4Encoder(1048576, 10);
        if ($automatic) {
            $encoder->runVideo($session, 'v', $args, array_sum($ticks), 70000, null, $wait);
        } else {
            $encoder->run($session, 'v', $args, $ticks, 70000, null, $wait);
            $session->finishTrack('v', $ticks, array_sum($ticks));
        }
        $result = $session->finish(0, true);
        $segments = $result['index']->tracks()['v']['segments'];
        self::assertSame(2, $waits);
        self::assertSame([70000, 70001], array_column($segments, 'sequence'));
        self::assertSame($ticks, array_column($segments, 'durationTicks'));
        self::assertSame([0, $ticks[0]], array_column($segments, 'startTicks'));
        return [$result['index']->jsonSerialize(), $result['receipts']];
    }

    public function testCleanExitDoesNotOverrideExpectedDuration(): void
    {
        foreach ([45567, 45569] as $expected) {
            $sink = $this->createMock(DeliverySink::class);
            $sink->method('ready')->willReturn(true);
            $sink->expects(self::once())->method('abort');
            $sink->expects(self::never())->method('receipts');
            try {
                (new FragmentedMp4Encoder(1048576, 10))->runVideo($this->session($sink), 'v', self::ARGS, $expected);
                self::fail('Unexpected video duration accepted.');
            } catch (\UnexpectedValueException $error) {
                self::assertStringContainsString('Invalid trim evidence', $error->getMessage());
            }
        }
    }

    private function pipeFixture(array $args): string
    {
        $media = new Process(array_merge(['ffmpeg', '-nostdin', '-v', 'error'], $args, [
            '-movflags', '+empty_moov+default_base_moof+frag_keyframe+skip_trailer', '-f', 'mp4', 'pipe:1',
        ]));
        return $media->mustRun()->getOutput();
    }

    public function testContainerTimelineRejectsInconsistentMetadata(): void
    {
        $bytes = $this->pipeFixture(self::ARGS);
        $start = strpos($bytes, 'moof') - 4;
        $end = strpos($bytes, 'moof', $start + 8) - 4;
        $init = substr($bytes, 0, $start);
        $first = substr($bytes, $start, $end - $start);
        $timeline = new Fmp4Timeline($init);
        self::assertSame(40960, $timeline->inspect($first, 0)['packetTicks']);
        self::assertSame(4608, $timeline->inspect(substr($bytes, $end), 40960)['packetTicks']);
        $mutate = static function (string $data, string $type, int $offset, int $value): string {
            $at = strpos($data, $type);
            self::assertNotFalse($at);
            return substr_replace($data, pack('N', $value), $at + 4 + $offset, 4);
        };
        foreach ([['trex', 4, 2], ['mdhd', 12, 0], ['stsd', 4, 2], ['moof', -8, 1],
            ['tfhd', 4, 2], ['tfhd', 8, 0], ['tfdt', 8, 1], ['trun', 4, 65537],
            ['trun', 8, 0], ['trun', 12, 0x1000000], ['trun', 16, 0xffffffff], ['mdat', -8, 8]] as [$type, $offset, $value]) {
            try {
                $changed = $mutate($init.$first, $type, $offset, $value);
                (new Fmp4Timeline(substr($changed, 0, $start)))->inspect(substr($changed, $start), 0);
                self::fail("Accepted invalid $type at $offset");
            } catch (\UnexpectedValueException $error) {
                self::assertStringContainsString('fMP4 timeline', $error->getMessage());
            }
        }
    }

    public function testContainerTimelineChecksReorderedFrames(): void
    {
        $args = array_merge(self::ARGS, ['-profile:v', 'main', '-bf', '2']);
        $bytes = $this->pipeFixture($args);
        $start = strpos($bytes, 'moof') - 4;
        $end = strpos($bytes, 'moof', $start + 8) - 4;
        $timeline = new Fmp4Timeline(substr($bytes, 0, $start));
        $first = substr($bytes, $start, $end - $start);
        $tail = substr($bytes, $end);
        $run = strpos($first, 'trun') + 4;
        self::assertSame(0xa05, unpack('N', $first, $run)[1]);
        $parsed = $timeline->inspect($first, 0);
        $origin = $parsed['presentationStartTicks'];
        self::assertSame(40960 + $origin, $parsed['presentationEndTicks']);
        self::assertSame(45568 + $origin, $timeline->inspect($tail, 40960, 40960 + $origin)['presentationEndTicks']);
        foreach ([[0, 0x2000a05], [28, $origin - 512], [28, $origin + 1], [28, 0xffffffff]] as [$at, $value]) {
            try {
                $timeline->inspect(substr_replace($first, pack('N', $value), $run + $at, 4), 0);
                self::fail('Invalid composition table accepted.');
            } catch (\UnexpectedValueException $error) {
                self::assertStringContainsString('fMP4 timeline', $error->getMessage());
            }
        }
        $this->expectException(\UnexpectedValueException::class);
        $timeline->inspect($tail, 40960, 40961 + $origin);
    }

    public function testRejectedEncoderOutput(): void
    {
        $bytes = $this->pipeFixture(self::ARGS);
        $offset = 0;
        foreach (['ftyp', 'moov', 'moof', 'mdat'] as $type) {
            self::assertSame($type, substr($bytes, $offset + 4, 4));
            $offset += unpack('N', $bytes, $offset)[1];
        }
        $this->rejectReplay($bytes, 3, 'Encoder exited unsuccessfully', 7);
        $this->rejectReplay(substr($bytes, 0, $offset), 2, 'Invalid trim evidence');
        $this->rejectReplay(substr($bytes, 0, -1), 2, 'Truncated fMP4 box');
        $this->rejectReplay($bytes."\x00\x00", 3, 'unsupported fMP4 box');
        $this->rejectReplay($bytes.substr($bytes, $offset), 3, 'discontinuous');
    }

    private function rejectReplay(string $bytes, int $writes, string $message, int $exit = 0): void
    {
        $file = tmpfile();
        $encoder = tempnam(sys_get_temp_dir(), 'vod-exit-');
        try {
            file_put_contents($encoder, "#!/bin/sh\ncat \"\$4\"\nexit $exit\n");
            chmod($encoder, 0700);
            fwrite($file, $bytes);
            fflush($file);
            $sink = $this->createMock(DeliverySink::class);
            $sink->method('ready')->willReturn(true);
            $sink->expects(self::exactly($writes))->method('write');
            $sink->expects(self::once())->method('abort');
            $sink->expects(self::never())->method('receipts');
            $runner = new FragmentedMp4Encoder(1048576, 10, $encoder);
            $args = [stream_get_meta_data($file)['uri']];
            if ($exit) $runner->run($this->session($sink), 'v', $args, [40960, 4608]);
            else $runner->runVideo($this->session($sink), 'v', $args, 45568);
            self::fail('Unexpected replay success.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        } finally {
            unlink($encoder);
            fclose($file);
        }
    }

    public function testSilentEncoderIsReapedBeforeAbort(): void
    {
        if (!function_exists('posix_kill')) self::markTestSkipped('POSIX process inspection unavailable.');
        $encoder = tempnam(sys_get_temp_dir(), 'vod-silent-');
        $pidFile = tmpfile();
        $path = stream_get_meta_data($pidFile)['uri'];
        try {
            file_put_contents($encoder, "#!/bin/sh\necho \$\$ > \"\$4\"\nexec sleep 30\n");
            chmod($encoder, 0700);
            $sink = $this->createMock(DeliverySink::class);
            $sink->expects(self::never())->method('ready');
            $sink->expects(self::once())->method('abort')->willReturnCallback(static function () use ($path) {
                $pid = (int) file_get_contents($path);
                self::assertGreaterThan(1, $pid);
                self::assertFalse(posix_kill($pid, 0));
            });
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Encoding cancelled');
            (new FragmentedMp4Encoder(1048576, 5, $encoder))->run($this->session($sink), 'v', [$path], [1],
                0, static fn () => (int) file_get_contents($path) > 1);
        } finally {
            unlink($encoder);
            fclose($pidFile);
        }
    }

    public function testAbortPaths(): void
    {
        foreach (['budget', 'cancel', 'timeout', 'extra', 'missing', 'exit', 'wait'] as $mode) {
            $sink = $this->createMock(DeliverySink::class);
            $sink->expects(self::once())->method('abort');
            $sink->expects(self::never())->method('receipts');
            $sink->method('ready')->willReturn(!in_array($mode, ['cancel', 'timeout', 'wait'], true));
            $session = $this->session($sink);
            $encoder = new FragmentedMp4Encoder($mode === 'budget' ? 4096 : 1048576, $mode === 'timeout' ? 0.5 : 10);
            $ticks = $mode === 'extra' ? [40960] : [40960, 4608];
            if ($mode === 'missing') $ticks[] = 1;
            $blocked = false;
            try {
                $encoder->run($session, 'v', $mode === 'exit' ? ['-invalid-option'] : self::ARGS, $ticks, 0,
                    static function () use (&$blocked, $mode) { return $blocked && $mode === 'cancel'; },
                    static function () use (&$blocked, $mode) {
                        $blocked = true;
                        if ($mode === 'wait') throw new \RuntimeException('Receiver failed.');
                        usleep(10000);
                    });
                self::fail('Expected rejection: '.$mode);
            } catch (\RuntimeException|\LengthException $error) {
                self::assertStringContainsString(match ($mode) {
                    'budget' => 'budget exceeded', 'cancel' => 'cancelled', 'timeout' => 'timed out',
                    'extra' => 'unexpected trailing', 'missing' => 'moof', 'exit' => 'ftyp', 'wait' => 'Receiver failed',
                }, $error->getMessage());
            }
            $session->abort();
        }
    }
}
