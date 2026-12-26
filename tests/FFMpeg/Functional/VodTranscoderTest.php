<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\{KeyMaterial, UnitProtector};
use FFMpeg\Format\Hls\Vod\{MediaIndex, PlaylistRenderer, SealedObjectSink, TranscodeBudget, TranscodePlan, TranscodeScheduler, VideoToolbox, VideoToolboxTrialFailed, VodTranscoder};
use FFMpeg\Format\Hls\Vod\{EncodingReport, RecoveryJournal};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class VodTranscoderTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') self::markTestSkipped('POSIX pipes required.');
        $this->path = tempnam(sys_get_temp_dir(), 'vod-source-');
        (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=640x360:rate=25',
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000', '-f', 'lavfi', '-i', 'sine=frequency=880:sample_rate=44100',
            '-map', '0:v', '-map', '1:a', '-map', '2:a', '-t', '3.56', '-c:v', 'libx264', '-preset', 'ultrafast',
            '-c:a', 'aac', '-f', 'mp4', $this->path]))->mustRun();
    }

    protected function tearDown(): void
    {
        if (isset($this->path) && is_file($this->path.'.ffmpeg')) unlink($this->path.'.ffmpeg');
        if (isset($this->path)) unlink($this->path);
    }

    private function plan(): TranscodePlan
    {
        return TranscodePlan::create('rev')->source($this->path)->segmentDuration(3.2)
            ->video('low', 'h264', 180, 400000)->video('high', 'hevc', 360, 900000)
            ->audio('zh', 1, 'zh', true)->audio('en', 2, 'en', sampleRate: 44100)
            ->groupBySegments(2)->joinInit();
    }

    private function sink(): SealedObjectSink
    {
        return new class(8388608) extends SealedObjectSink {
            public int $blocked = 2;
            public int $aborts = 0;
            public function ready(string $objectId, int $length): bool { return $this->blocked-- <= 0; }
            protected function submit(string $objectId, $stream): array
            {
                $bytes = stream_get_contents($stream);
                return ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
            }
            protected function discard(): void { ++$this->aborts; }
        };
    }

    public function testProbeAndOrderedLadder(): void
    {
        $runner = new VodTranscoder();
        $info = $runner->probe($this->path);
        self::assertSame(['h264', 'aac', 'aac'], array_column($info['streams'], 'codec_name'));
        self::assertSame('44100', $info['streams'][2]['sample_rate']);
        self::assertSame('25/1', $info['streams'][0]['avg_frame_rate']);
        self::assertArrayNotHasKey('filename', $info['format']);
        $target = ['codec' => 'h264', 'height' => 360, 'bitrate' => 900000];
        $large = ['hd' => ['height' => 720] + $target];
        $plan = $runner->ladder('rev', $this->path, $large + ['avc' => $target, 'skip' => ['bitrate' => 800000] + $target,
            'hevc' => ['codec' => 'hevc'] + $target, 'low' => ['height' => 180] + $target])->audio('en', 2, 'en');
        self::assertSame(['avc', 'hevc', 'low', 'en'], array_keys($runner->resources($plan)['encoderThreads']));
        self::assertSame(900000, $plan->definition()['outputs']['avc']['bitrate']);
        $this->expectException(\InvalidArgumentException::class);
        $runner->ladder('rev', $this->path, $large);
    }

    public function testAutomaticLadderRates(): void
    {
        $runner = new VodTranscoder();
        $plan = $runner->ladder('rev', $this->path, [
            'low' => ['codec' => 'h264', 'height' => 180, 'bitrate' => 'auto'],
            'hevc' => ['codec' => 'hevc', 'height' => 180, 'bitrate' => 'auto'],
            'tiny' => ['codec' => 'h264', 'height' => 90, 'bitrate' => 'auto'],
            'high' => ['codec' => 'h264', 'height' => 360, 'bitrate' => 800000],
        ]);
        self::assertSame([144000, 100800, 64000, 800000], array_column($plan->definition()['outputs'], 'bitrate'));
    }

    public function testExplainUsesActualBoundariesAndNeverMutatesThePlan(): void
    {
        $runner = new VodTranscoder(autoThreads: true, maxEncoderThreads: 3);
        $plan = TranscodePlan::create('rev')->source($this->path)->segmentDuration(3.2)
            ->video('top', 'h264', 360, 5000000)->video('low', 'h264', 180, 400000)
            ->audio('en', 1, 'en', channels: 1);
        $before = $plan->definition();
        $advice = $runner->explain($plan, ['aac'], ['encoders' => []]);
        self::assertSame('partial', $advice['strategy']);
        self::assertSame(['gop_or_rate', 'video_format', 'copy_verified'], array_column($advice['tracks'], 'reason'));
        self::assertSame([2, 1, 0], array_column($advice['tracks'], 'threads'));
        self::assertSame(['target_codec', 'encoder_missing'], $advice['tracks']['top']['blockers']);
        self::assertSame([], $advice['tracks']['en']['blockers']);
        self::assertSame(['encoderThreads', 'encoderProcesses', 'isolatedTrack', 'copyFallbackReasons'], array_keys($advice['resources']));
        self::assertArrayNotHasKey('compileArgs', $advice['resources']);
        self::assertArrayNotHasKey('copyFallbacks', $advice['resources']);
        self::assertSame($before, $plan->definition());
        self::assertSame(1, $runner->resources($plan)['encoderThreads']['en']);
    }

    public function testExplainAudioMismatchAndStrictCopy(): void
    {
        $runner = new VodTranscoder();
        $plan = TranscodePlan::create('rev')->source($this->path)->audio('a', 1, 'en', channels: 2);
        $advice = $runner->explain($plan);
        self::assertSame('transcode', $advice['strategy']);
        self::assertSame('audio_format', $advice['tracks']['a']['reason']);
        self::assertNull($advice['tracks']['a']['targetSupported']);
        self::assertNull($advice['tracks']['a']['encoderListed']);
        $this->expectException(\UnexpectedValueException::class);
        $runner->explain($plan->video('strict', 'hevc', 360, 5000000, copy: true));
    }

    public function testPreferredCopyReschedulesBeforeProtectedDelivery(): void
    {
        $runner = new VodTranscoder(isolateHighest: true, autoThreads: true, maxEncoderThreads: 3);
        $plan = TranscodePlan::create('rev')->source($this->path)->segmentDuration(3.2)
            ->video('top', 'h264', 360, 5000000)->preferCopy('top')
            ->video('low', 'h264', 180, 400000)->preferCopy('low')
            ->audio('en', 1, 'en', channels: 1)->preferCopy('en');
        $resources = $runner->resources($plan, reuseForRun: true);
        self::assertSame(['top' => 2, 'low' => 1, 'en' => 0], $resources['encoderThreads']);
        self::assertSame('top', $resources['isolatedTrack']);
        self::assertStringContainsString('GOP', $resources['copyFallbacks']['top']);
        self::assertStringContainsString('video copy', $resources['copyFallbacks']['low']);
        $result = $runner->runExperimentalProtected($plan, $this->sink(), new KeyMaterial(random_bytes(32)), revision: 2);
        self::assertSame($resources['copyFallbacks'], $result['copyFallbacks']);
        self::assertSame(2, $result['encoderProcesses']);
        self::assertCount(3, $result['index']->tracks());
        $sink = $this->sink();
        try {
            (new VodTranscoder(maxEncoderThreads: 1))->run($plan, $sink);
            self::fail('Unbudgeted fallback');
        } catch (\LengthException $error) {
            self::assertSame(2, $sink->blocked);
        }
    }

    public function testCopyPolicyRespectsRateChannelsAndStrictRequests(): void
    {
        $runner = new VodTranscoder();
        $plan = TranscodePlan::create('rev')->source($this->path)->video('v', 'h264', 360, 64000)->preferCopy('v')
            ->audio('a', 1, 'en', channels: 2)->preferCopy('a');
        $preview = $runner->resources($plan);
        self::assertStringContainsString('bandwidth', $preview['copyFallbacks']['v']);
        self::assertStringContainsString('audio copy', $preview['copyFallbacks']['a']);
        self::assertSame(['v' => 2, 'a' => 1], $preview['encoderThreads']);
        $plan->video('strict', 'hevc', 360, 5000000, copy: true);
        $this->expectException(\UnexpectedValueException::class);
        $runner->resources($plan);
    }

    public function testPreviewReusesOnePacketScanOnlyOnce(): void
    {
        $wrapper = tempnam(sys_get_temp_dir(), 'vod-probe-');
        $counter = tempnam(sys_get_temp_dir(), 'vod-count-');
        try {
            file_put_contents($wrapper, "#!/bin/sh\ncase \"\$*\" in *packet=stream_index,*) echo scan >> ".escapeshellarg($counter).";; esac\nexec ffprobe \"\$@\"\n");
            chmod($wrapper, 0700);
            $runner = new VodTranscoder(ffprobe: $wrapper);
            $plan = TranscodePlan::create('rev')->source($this->path)->audio('a', 1, 'en', channels: 1)->preferCopy('a')
                ->audio('b', 1, 'fr', channels: 1, copy: true)
                ->audio('c', 2, 'de', sampleRate: 44100, channels: 1, copy: true);
            $runner->resources($plan, reuseForRun: true);
            self::assertCount(1, file($counter));
            $runner->run($plan, $this->sink());
            self::assertCount(1, file($counter));
            $runner->run($plan, $this->sink());
            self::assertCount(2, file($counter));
            $runner->resources($plan, reuseForRun: true);
            $runner->run($plan->segmentDuration(2), $this->sink());
            self::assertCount(4, file($counter));
            $runner->resources($plan, reuseForRun: true);
            file_put_contents($this->path, 'changed', FILE_APPEND);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Input changed since preview');
            $runner->run($plan, $this->sink());
        } finally {
            unlink($wrapper);
            unlink($counter);
        }
    }

    public function testProbeReportsSubtitlesAndRejectsPqLadder(): void
    {
        $process = new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=size=320x180:rate=25',
            '-f', 'srt', '-i', 'pipe:0', '-t', '1', '-c:v', 'libx264', '-vf',
            'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc', '-c:s', 'mov_text',
            '-metadata:s:s:0', 'language=eng', '-f', 'mp4', $this->path]);
        $process->setInput("1\n00:00:00,000 --> 00:00:00,900\nCaption\n\n")->mustRun();
        $runner = new VodTranscoder();
        $streams = $runner->probe($this->path)['streams'];
        self::assertSame('smpte2084', $streams[0]['color_transfer']);
        self::assertSame('subtitle', $streams[1]['codec_type']);
        self::assertSame('eng', $streams[1]['tags']['language']);
        $this->expectException(\UnexpectedValueException::class);
        $runner->ladder('rev', $this->path, ['v' => ['codec' => 'h264', 'height' => 180, 'bitrate' => 400000]]);
    }

    public function testCopyCancellationDuringPreflight(): void
    {
        $plan = TranscodePlan::create('rev')->source($this->path)->audio('a', 1, 'en', channels: 1)->preferCopy('a');
        $sink = $this->sink();
        $calls = 0;
        try {
            (new VodTranscoder())->run($plan, $sink, static function () use (&$calls) { return ++$calls >= 2; });
            self::fail('Expected cancellation.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('cancelled', $error->getMessage());
            self::assertSame(2, $calls);
            self::assertSame(2, $sink->blocked);
            self::assertSame(0, $sink->aborts);
        }
    }

    private function packetHashes(string $path, int $index): array
    {
        $process = new Process(['ffprobe', '-v', 'error', '-select_streams', (string) $index, '-show_entries',
            'packet=data_hash', '-show_data_hash', 'sha256', '-of', 'json', $path]);
        $packets = json_decode($process->mustRun()->getOutput(), true, 16, JSON_THROW_ON_ERROR)['packets'];
        $hashes = array_column($packets, 'data_hash');
        self::assertNotEmpty($hashes);
        self::assertCount(count($packets), $hashes);
        return $hashes;
    }

    public function testCopyPreservesEveryVideoAndAudioPacket(): void
    {
        foreach (['h264', 'hevc'] as $codec) {
            $options = $codec === 'hevc' ? ['-c:v', 'libx265', '-tag:v', 'hvc1', '-x265-params',
                'pools=none:frame-threads=1:open-gop=0:scenecut=0:log-level=error'] : ['-c:v', 'libx264', '-sc_threshold', '0'];
            (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
                '-f', 'lavfi', '-i', 'sine=sample_rate=48000', '-t', '3.56', ...$options, '-g', '80', '-bf', '2',
                '-c:a', 'aac', '-f', 'mp4', $this->path]))->mustRun();
            $plan = TranscodePlan::create('rev')->source($this->path)->segmentDuration(3.2)
                ->video('v', $codec, 180, 600000, copy: true)->audio('a', 1, 'en', channels: 1, copy: true)
                ->singleFile()->joinInit();
            $runner = new VodTranscoder(maxEncoderThreads: 1, autoThreads: true);
            self::assertSame('remux', $runner->explain($plan)['strategy']);
            self::assertSame(['v' => 0, 'a' => 0], $runner->resources($plan)['encoderThreads']);
            $sink = new class(8388608) extends SealedObjectSink {
                public array $bytes = [];
                protected function submit(string $objectId, $stream): array
                {
                    $bytes = $this->bytes[$objectId] = stream_get_contents($stream);
                    return ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
                }
                protected function discard(): void { $this->bytes = []; }
            };
            $tracks = $runner->run($plan, $sink)['index']->tracks();
            self::assertSame(170880, $tracks['a']['durationTicks']);
            self::assertSame(1024, $tracks['a']['primingSamples']);
            self::assertContains($tracks['a']['paddingSamples'], [0, 128]);
            $file = tempnam(sys_get_temp_dir(), 'vod-copy-');
            try {
                foreach (['v', 'a'] as $index => $id) {
                    file_put_contents($file, $sink->bytes[$tracks[$id]['init']['objectId']]);
                    self::assertSame($this->packetHashes($this->path, $index), $this->packetHashes($file, 0));
                }
            } finally { unlink($file); }
        }
    }

    public function testRejectsHevcOpenGopCopy(): void
    {
        (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
            '-t', '3.56', '-c:v', 'libx265', '-tag:v', 'hvc1', '-g', '80', '-x265-params',
            'pools=none:frame-threads=1:open-gop=1:scenecut=0:log-level=error', '-f', 'mp4', $this->path]))->mustRun();
        $plan = TranscodePlan::create('rev')->source($this->path)->segmentDuration(3.2)->video('v', 'hevc', 180, 600000, true);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('copy');
        (new VodTranscoder())->resources($plan);
    }

    public function testCopyPreflightRejectsBeforeDelivery(): void
    {
        $runner = new VodTranscoder();
        $base = TranscodePlan::create('rev')->source($this->path)->segmentDuration(3.2);
        foreach ([(clone $base)->video('v', 'h264', 360, 400000, true), // Missing IDR at frame 80.
            (clone $base)->video('v', 'h264', 180, 400000, true),
            (clone $base)->audio('a', 1, 'en', channels: 2, copy: true)] as $plan) {
            $sink = $this->sink();
            try {
                $runner->run($plan, $sink);
                self::fail('Expected incompatible copy rejection.');
            } catch (\UnexpectedValueException $error) {
                self::assertStringContainsString('copy', $error->getMessage());
                self::assertSame(2, $sink->blocked);
                self::assertSame(0, $sink->aborts);
            }
        }
    }

    /** Simulate the hardware process boundary, retaining real software encoding and packaging. */
    private function fixtureBackend(string $mode): VodTranscoder
    {
        $binary = $this->path.'.ffmpeg';
        if (is_file($binary)) unlink($binary);
        file_put_contents($binary, str_replace('MODE', $mode, <<<'SH'
#!/bin/sh
case " $* " in
    *"_videotoolbox "*)
        if [ MODE = emulate ]; then
            # Software surrogate for the process contract. Never use for performance measurements.
            skip=0
            for arg do
                shift
                if [ "$skip" = 1 ]; then skip=0; continue; fi
                case "$arg" in
                    -allow_sw) skip=1 ;;
                    h264_videotoolbox) set -- "$@" libx264 -sc_threshold 0 -threads 2 ;;
                    hevc_videotoolbox) set -- "$@" libx265 -x265-params pools=none:open-gop=0:scenecut=0:log-level=error ;;
                    *) set -- "$@" "$arg" ;;
                esac
            done
            exec ffmpeg "$@"
        fi
        case " $* " in
            *" -progress "*)
                case MODE in
                    slow) sleep 2; exit 1 ;;
                    pass) echo 'frame=8'; echo 'progress=end'; exit 0 ;;
                    busy) echo 'Cannot create compression session: -12915' >&2; exit 1 ;;
                    deniedlater) echo 'Cannot create compression session: -12908' >&2; echo 'Permission denied' >&2; exit 1 ;;
                    invalidstatus) echo 'Cannot create compression session: -129080' >&2; exit 1 ;;
                    extra) echo 'Cannot create compression session: -12908' >&2; echo 'Invalid argument' >&2; exit 1 ;;
                    denied) echo 'Permission denied' >&2; echo 'Cannot create compression session: -12908' >&2; exit 1 ;;
                    unknown) echo 'invalid private input' >&2; exit 1 ;;
                    *) echo 'Cannot create compression session: -12908' >&2; exit 1 ;;
                esac ;;
            *) exit 9 ;;
        esac ;;
    *" -c:v libx264 "*) if [ MODE = retryfail ]; then exit 10; fi ;;
esac
exec ffmpeg "$@"
SH));
        chmod($binary, 0700);
        return new VodTranscoder(timeoutSeconds: $mode === 'slow' ? 0.7 : 3600, ffmpeg: $binary, videoBackend: 'videotoolbox');
    }

    public function testPreferredSimulatedSessionPreservesDeliveryBoundaries(): void
    {
        foreach (['success', 'delivery'] as $mode) {
            $report = new EncodingReport();
            $budget = new TranscodeBudget(1, 4, 8, 2, 0, 100000000, 100000000);
            $progress = $mode === 'delivery' ? static function () { throw new VideoToolboxTrialFailed(['delivery'], -12908); } : null;
            try {
                $result = $this->fixtureBackend('emulate')->runWithPolicy($this->plan(), $this->sink(),
                    'hardware_preferred', $budget, 'job', 1, 0, $report, progress: $progress, wait: static function () {});
                self::assertSame('success', $mode);
                self::assertSame([40960, 4608], array_column($result['index']->tracks()['low']['segments'], 'packetTicks'));
            } catch (VideoToolboxTrialFailed $error) {
                self::assertSame('delivery', $mode);
                self::assertSame(['delivery'], $error->tracks);
            }
            $data = $report->jsonSerialize();
            self::assertSame('videotoolbox', $data['actualBackend']);
            self::assertSame('passed', $data['trial']);
            self::assertSame(0, $data['retryCount']);
            self::assertSame($budget->limits(), $budget->available());
        }
    }

    public function testSharedTrialCannotRetryInputPipeline(): void
    {
        $this->fixtureBackend('missing');
        $runner = new VodTranscoder(ffmpeg: $this->path.'.ffmpeg', videoBackend: 'videotoolbox-pipeline');
        $report = new EncodingReport();
        $budget = new TranscodeBudget(1, 4, 8, 2, 2, 100000000, 100000000);
        try {
            $runner->runWithPolicy($this->plan(), $this->sink(), 'hardware_preferred', $budget, 'group', 1, 0, $report);
            self::fail('Expected pipeline trial failure.');
        } catch (VideoToolboxTrialFailed $failure) {
            self::assertSame(['low', 'high'], $failure->tracks);
            self::assertSame(0, $report->jsonSerialize()['retryCount']);
            self::assertSame($budget->limits(), $budget->available());
        }
    }

    public function testPolicyRecognizesOnlyPrimarySessionDiagnostics(): void
    {
        foreach (['extra' => -12908, 'busy' => -12915] as $mode => $expected) {
            $report = new EncodingReport();
            $budget = new TranscodeBudget(1, 4, 8, 2, 0, 100000000, 100000000);
            $this->fixtureBackend($mode)->runWithPolicy($this->plan(), $this->sink(), 'hardware_preferred',
                $budget, 'trial', 1, 0, $report, wait: static function () {});
            $data = $report->jsonSerialize();
            self::assertSame($expected, $data['hardwareFailure']['sessionStatus']);
            self::assertSame('software', $data['actualBackend']);
            self::assertTrue($data['fallback']);
            self::assertSame(1, $data['retryCount']);
            self::assertSame($budget->limits(), $budget->available());
        }
    }

    public function testCancellationBeforeAdmissionAndReplayedJournalNeverOpenSoftware(): void
    {
        foreach (['cancel', 'journal', 'fingerprint'] as $mode) {
            $report = new EncodingReport();
            $budget = new TranscodeBudget(1, 4, 8, 2, 0, 100000000, 100000000);
            $runner = $this->fixtureBackend('missing');
            $sink = $this->sink();
            $expected = $mode === 'fingerprint' ? str_repeat('0', 64) : hash_file('sha256', $this->path);
            $records = $mode === 'journal' ? new \ArrayIterator(['corrupt']) : [];
            $journal = new RecoveryJournal($expected, $records, 0, static function () { self::fail('Append before delivery'); },
                static fn () => [], static fn () => '');
            $aborted = false;
            try {
                $runner->runWithPolicy($this->plan(), $sink, 'hardware_preferred', $budget, 'task', 1, 0, $report,
                    static fn () => $mode === 'cancel' && $budget->available()['hardwareEncoders'] < 2, journal: $journal);
                self::fail('Expected failure.');
            } catch (\RuntimeException $error) {
                $aborted = true;
                if ($mode === 'cancel') self::assertStringContainsString('cancel', $error->getMessage());
                if ($mode === 'journal') self::assertInstanceOf(VideoToolboxTrialFailed::class, $error);
                if ($mode === 'fingerprint') self::assertInstanceOf(\UnexpectedValueException::class, $error);
            }
            self::assertTrue($aborted);
            self::assertSame(0, $report->jsonSerialize()['retryCount']);
            self::assertSame([], $sink->receipts());
            self::assertSame($budget->limits(), $budget->available());
        }
    }

    public function testPolicyRetryAndAdmission(): void
    {
        $worker = $this->fixtureBackend('missing');
        $budget = new TranscodeBudget(1, 4, 8, 2, 0, 100000000, 100000000);
        $report = new EncodingReport();
        $records = [];
        $sink = $this->sink();
        $journal = new RecoveryJournal(hash_file('sha256', $this->path), [], 0,
            static function ($record) use (&$records) { $records[] = $record; }, static fn ($id) => $sink->receipts()[$id], static fn () => '');
        $result = $worker->runWithPolicy($this->plan(), $sink, 'hardware_preferred', $budget, 'job', 1, 0,
            $report, wait: static function () {}, journal: $journal);
        $data = json_decode(json_encode($report, JSON_THROW_ON_ERROR), true);
        self::assertSame('software', $data['actualBackend']);
        self::assertSame(-12908, $data['hardwareFailure']['sessionStatus']);
        self::assertSame(1, $data['retryCount']);
        self::assertSame([2, 0], array_column(array_column($data['attempts'], 'budget'), 'hardwareEncoders'));
        self::assertSame(['failed', 'success'], array_column(array_column($data['attempts'], 'report'), 'status'));
        self::assertNotEmpty($records);
        self::assertNotEmpty($result['receipts']);
        self::assertSame($budget->limits(), $budget->available());
        self::assertStringNotContainsString($this->path, json_encode($report));
        self::assertGreaterThan(0, $data['encodeMs']);
    }

    public function testPolicySoftwareBypassesHardware(): void
    {
        $report = new EncodingReport();
        $this->fixtureBackend('missing')->runWithPolicy($this->plan(), $this->sink(), 'software',
            new TranscodeBudget(1, 4, 8, 0, 0, 100000000, 100000000), 'job', 1, 0, $report, wait: static function () {});
        self::assertSame('unattempted', $report->jsonSerialize()['trial']);
        self::assertSame(0, $report->jsonSerialize()['retryCount']);
    }

    public function testPolicyFailuresAreTerminal(): void
    {
        foreach (['strict', 'unknown', 'cancel', 'budget', 'retryfail', 'pass', 'invalid', 'restore', 'slow', 'delivery', 'denied', 'deniedlater', 'invalidstatus'] as $mode) {
            $report = new EncodingReport();
            $budget = new TranscodeBudget(1, 4, $mode === 'budget' ? 2 : 8, 2, 0, 100000000, 100000000);
            $plan = $mode === 'invalid' ? TranscodePlan::create('bad')->source($this->path.'.absent') : $this->plan();
            $journal = $mode === 'restore' ? new RecoveryJournal(hash_file('sha256', $this->path), ['invalid'], 1,
                static fn () => null, static fn () => [], static fn () => '') : null;
            try {
                $sink = $this->sink();
                $this->fixtureBackend($mode)->runWithPolicy($plan, $sink,
                    $mode === 'strict' ? 'hardware_required' : 'hardware_preferred', $budget, 'job', 1, 0,
                    $report, static fn () => $mode === 'cancel',
                    progress: $mode === 'delivery' ? static function () { throw new VideoToolboxTrialFailed(['fake'], -12908); } : null,
                    wait: static function () {}, journal: $journal);
                $error = null;
            } catch (\Exception $error) {
                self::assertStringNotContainsString('private input', json_encode($report, JSON_THROW_ON_ERROR));
                $data = $report->jsonSerialize();
                self::assertSame(in_array($mode, ['delivery', 'retryfail'], true) ? 1 : 0, $data['retryCount'], $mode);
                self::assertSame($budget->limits(), $budget->available());
                if ($mode === 'delivery') self::assertSame(['fake'], $error->tracks);
                if ($mode === 'slow') self::assertStringContainsString('time', strtolower($error->getMessage()));
                if ($mode === 'pass') self::assertSame('passed', $data['trial']);
                if ($mode === 'budget') self::assertInstanceOf(\LengthException::class, $error);
                if ($mode === 'strict') self::assertInstanceOf(VideoToolboxTrialFailed::class, $error);
                if (in_array($mode, ['denied', 'deniedlater'], true)) self::assertNull($data['hardwareFailure']['sessionStatus']);
                if ($mode === 'restore') self::assertInstanceOf(VideoToolboxTrialFailed::class, $error);
                if ($mode === 'retryfail') self::assertNotInstanceOf(VideoToolboxTrialFailed::class, $error);
            }
            self::assertNotNull($error, $mode);
        }
    }

    public function testHardwareTrialAllowsFreshSoftwareRetry(): void
    {
        $plan = $this->plan();
        $binary = getenv('F20_EXPECT_UNAVAILABLE') === '1' ? 'ffmpeg' : PHP_BINARY;
        $hardware = new VodTranscoder(ffmpeg: $binary, videoBackend: 'videotoolbox-pipeline');
        $sink = $this->sink();
        try {
            $hardware->run($plan, $sink);
            self::fail('Expected shared pipeline failure.');
        } catch (VideoToolboxTrialFailed $failure) {
            self::assertSame(['low', 'high'], $failure->tracks);
            self::assertSame(2, $sink->blocked);
            self::assertSame(0, $sink->aborts);
        }

        $software = new VodTranscoder(videoBackend: 'software');
        $resources = $software->resources($plan, reuseForRun: true);
        self::assertArrayNotHasKey('hardwareEncoders', $resources);
        self::assertArrayNotHasKey('hardwareDecodeProcesses', $resources);
        $result = $software->run($plan, $sink, wait: static function () {});
        $tracks = $result['index']->tracks();
        foreach (['low' => 'avc1.', 'high' => 'hvc1.'] as $id => $codec) {
            self::assertStringStartsWith($codec, $tracks[$id]['codec']);
            self::assertSame([40960, 4608], array_column($tracks[$id]['segments'], 'packetTicks'));
        }
        self::assertCount(4, $result['receipts']);
    }

    public function testHardwareTrialFailsBeforeDelivery(): void
    {
        $runner = new VodTranscoder(ffmpeg: PHP_BINARY, maxEncoderThreads: 4, videoBackend: 'videotoolbox');
        self::assertSame(['h264' => false, 'hevc' => false], $runner->probeVideoToolbox());
        $plan = $this->plan();
        $budget = $runner->resources($plan, reuseForRun: true);
        self::assertSame(['low' => 'h264_videotoolbox', 'high' => 'hevc_videotoolbox'], $budget['hardwareEncoders']);
        self::assertSame([1, 1, 1, 1], array_values($budget['encoderThreads']));
        $sink = $this->sink();
        try {
            $runner->run($plan, $sink);
            self::fail('Expected hardware trial failure.');
        } catch (VideoToolboxTrialFailed $e) {
            self::assertSame(['low'], $e->tracks);
            self::assertStringContainsString('VideoToolbox trial failed for low', $e->getMessage());
            self::assertSame(2, $sink->blocked);
            self::assertSame(0, $sink->aborts);
        }
        $this->expectException(\InvalidArgumentException::class);
        new VodTranscoder(videoBackend: 'auto');
    }

    public function testSharedBudgetChargesActualFallbackAndReleasesAfterCancellation(): void
    {
        $runner = new VodTranscoder(videoBackend: 'videotoolbox-lanczos', memoryStagingBytes: 1025);
        $plan = $this->plan()->preferCopy('low');
        $resources = $runner->resources($plan, reuseForRun: true);
        self::assertArrayHasKey('low', $resources['copyFallbacks']);
        $budget = new TranscodeBudget(2, 2, 8, 3, 2, 4096, 134217728);
        $idle = $budget->available();
        self::assertTrue($budget->tryAcquire('one', $resources, 1024, 2));
        try {
            self::assertSame(1, $budget->available()['hardwareEncoders']);
            self::assertSame(2048, $budget->available()['memoryBytes']);
            self::assertFalse($budget->tryAcquire('two', $resources, 1024, 2));
            $runner->run($plan, $this->sink(), cancelled: static fn () => true);
            self::fail('Expected cancellation.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('cancelled', $error->getMessage());
        } finally {
            $budget->release('one');
        }
        self::assertSame($idle, $budget->available());
    }

    public function testSoftwareCanUseRemainingCapacityWhileHardwareIsFull(): void
    {
        $budget = new TranscodeBudget(2, 3, 10, 2, 1, 2048, 134217728);
        $idle = $budget->available();
        $plan = $this->plan();
        $hardware = (new VodTranscoder(videoBackend: 'videotoolbox-lanczos'))->resources($plan);
        $software = new VodTranscoder(isolateHighest: true);
        $preview = $software->resources($plan, reuseForRun: true);
        self::assertTrue($budget->tryAcquire('hardware', $hardware, 1024, 1));
        $remaining = $budget->available();
        self::assertSame(0, $remaining['hardwareEncoders']);
        self::assertTrue($budget->tryAcquire('software', $preview, 1024, 1));
        try {
            self::assertSame(0, array_sum($budget->available()));
            $result = $software->run($plan, $this->sink(), wait: static function () {});
            self::assertSame(2, $result['encoderProcesses']);
        } finally {
            $budget->release('software');
        }
        self::assertSame($remaining, $budget->available());
        $budget->release('hardware');
        self::assertSame($idle, $budget->available());
    }

    public function testHardwarePipelineBudgetAndCopyFallback(): void
    {
        $backend = 'videotoolbox-pipeline';
        $plan = $this->plan();
        foreach ([[true, false, 1], [true, true, 2], [false, false, 2]] as [$shared, $isolate, $count]) {
            $runner = new VodTranscoder(sharedDecode: $shared, isolateHighest: $isolate, videoBackend: $backend, maxHardwareEncoders: 2);
            $resources = $runner->resources($plan);
            self::assertSame($count, $resources['hardwareDecodeProcesses']);
            self::assertCount(2, $resources['hardwareEncoders']);
        }
        $runner = new VodTranscoder(videoBackend: $backend, maxHardwareEncoders: 0);
        $audio = TranscodePlan::create('audio')->source($this->path)->audio('en', 1, 'en', channels: 1, copy: true);
        self::assertArrayNotHasKey('hardwareDecodeProcesses', $runner->resources($audio));
        self::assertArrayHasKey('en', $runner->run($audio, $this->sink())['index']->tracks());
        $plan = $audio->video('low', 'h264', 180, 400000)->preferCopy('low');
        $sink = $this->sink();
        try {
            $runner->run($plan, $sink);
            self::fail('Unbudgeted hardware fallback.');
        } catch (\LengthException $e) {
            self::assertStringContainsString('Hardware encoder budget', $e->getMessage());
            self::assertSame(2, $sink->blocked);
        }
        $this->expectException(\InvalidArgumentException::class);
        new VodTranscoder(maxHardwareEncoders: 65);
    }

    public function testVideoToolboxPipeline(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') self::markTestSkipped('VideoToolbox requires macOS.');
        $runner = new VodTranscoder(videoBackend: 'videotoolbox-pipeline', maxHardwareEncoders: 2);
        if (in_array(false, $runner->probeVideoToolbox(), true)) self::markTestSkipped('Both hardware codecs required.');
        $plan = $this->plan();
        $runner->resources($plan, reuseForRun: true);
        $result = $runner->runExperimentalProtected($plan, $this->sink(), new KeyMaterial(random_bytes(32)), revision: 2,
            wait: static function () {});
        foreach (['low', 'high'] as $id) {
            self::assertSame([40960, 4608], array_column($result['index']->tracks()[$id]['segments'], 'packetTicks'));
        }
    }

    public function testVideoToolboxLanczos(): void
    {
        $runner = new VodTranscoder(videoBackend: 'videotoolbox-lanczos', maxHardwareEncoders: 2);
        $plan = $this->plan();
        $resources = $runner->resources($plan, reuseForRun: true);
        self::assertSame(1, $resources['hardwareDecodeProcesses']);
        self::assertCount(2, $resources['hardwareEncoders']);
        if (PHP_OS_FAMILY !== 'Darwin' || in_array(false, $runner->probeVideoToolbox(), true)) {
            self::markTestSkipped('VideoToolbox requires both hardware codecs.');
        }
        $result = $runner->runExperimentalProtected($plan, $this->sink(), new KeyMaterial(random_bytes(32)), revision: 2,
            wait: static function () {});
        $tracks = $result['index']->tracks();
        foreach (['low' => '320x180', 'high' => '640x360'] as $id => $resolution) {
            self::assertSame($resolution, $tracks[$id]['resolution']);
            self::assertSame([40960, 4608], array_column($tracks[$id]['segments'], 'packetTicks'));
        }
        self::assertArrayHasKey($result['descriptorRef'], $result['receipts']);
    }

    public function testVideoToolboxRejectsWrongBoundaries(): void
    {
        $output = new VideoToolbox('hevc_videotoolbox', '', 2, 400000, 10, 2);
        $idr = pack('NCC', 2, 19 << 1, 1);
        $cra = pack('NCC', 2, 21 << 1, 1);
        $parsed = ['packets' => [[0, 0, 10, 6], [10, 10, 10, 6]], 'packetTicks' => 20];
        $output->check($idr.$idr, $parsed, 0);
        $variable = ['packets' => [[0, 0, 9, 6], [9, 9, 11, 6]], 'packetTicks' => 20];
        foreach (['IDR boundary' => [$cra.$idr, $parsed, 0], 'frame timing' => [$idr.$idr, $variable, 0],
            'fragment 1' => [$idr.$idr, $parsed, 1]] as $reason => $args) {
            try {
                $output->check(...$args);
                self::fail('Invalid hardware fragment accepted.');
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function testVideoToolboxProtectedLadder(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') self::markTestSkipped('VideoToolbox requires macOS.');
        $runner = new VodTranscoder(autoThreads: true, videoBackend: 'videotoolbox');
        if (in_array(false, $runner->probeVideoToolbox(), true)) self::markTestSkipped('Both hardware codecs required.');
        $plan = $this->plan();
        self::assertSame([1, 1, 1, 1], array_values($runner->resources($plan)['encoderThreads']));
        $result = $runner->runExperimentalProtected($plan, $this->sink(), new KeyMaterial(random_bytes(32)), revision: 2,
            wait: static function () {});
        $tracks = $result['index']->tracks();
        foreach (['low' => 'avc1.', 'high' => 'hvc1.'] as $id => $codec) {
            self::assertStringStartsWith($codec, $tracks[$id]['codec']);
            self::assertSame([40960, 4608], array_column($tracks[$id]['segments'], 'packetTicks'));
        }
        self::assertArrayHasKey($result['descriptorRef'], $result['receipts']);
        $fractional = TranscodePlan::create('fps')->source($this->path)->frameRate(30000, 1001)
            ->video('v', 'h264', 180, 500000)->segmentDuration(2)->singleFile();
        $track = $runner->run($fractional, $this->sink())['index']->tracks()['v'];
        self::assertSame([60060, 47047], array_column($track['segments'], 'durationTicks'));
    }

    public function testSharedAndIndependent(): void
    {
        foreach ([[false, false, 0], [true, false, 0], [true, true, 16384], [true, true, 2097152]] as [$shared, $isolate, $memory]) {
            $sink = $this->sink();
            $progress = [];
            $waits = 0;
            $result = (new VodTranscoder(2097152, 30, $shared, 1, isolateHighest: $isolate, memoryStagingBytes: $memory))->run($this->plan(), $sink,
                progress: static function ($id, $seq, $bytes) use (&$progress) {
                    self::assertGreaterThan(0, $bytes);
                    $progress[$id][] = $seq;
                }, wait: static function () use (&$waits) { ++$waits; });
            self::assertSame(2, $waits);
            self::assertSame(0, $sink->aborts);
            self::assertSame($shared ? ($isolate ? 2 : 1) : 4, $result['encoderProcesses']);
            self::assertLessThanOrEqual(2097152, $result['peakStagingBytes']);
            $index = MediaIndex::fromJson($result['index']->toJson(), 'rev', 'clear');
            $tracks = $index->tracks();
            foreach (['low', 'high', 'zh', 'en'] as $id) self::assertSame([0, 1], $progress[$id]);
            foreach (['low', 'high'] as $id) self::assertSame([40960, 4608], array_column($tracks[$id]['segments'], 'packetTicks'));
            self::assertSame('320x180', $tracks['low']['resolution']);
            self::assertMatchesRegularExpression('/^avc1\.[0-9a-f]{6}$/', $tracks['low']['codec']);
            self::assertStringStartsWith('hvc1.1.6.', $tracks['high']['codec']);
            $timing = (new PlaylistRenderer())->aacTiming($index, array_keys($tracks));
            self::assertSame([170880, 156996], array_column($timing['tracks'], 'validSamples'));
            if ($shared) {
                self::assertSame($previous['index']->tracks(), $index->tracks());
                self::assertEquals($previous['index']->sizes(), $index->sizes());
                self::assertEquals($previous['receipts'], $result['receipts']);
            }
            $previous = $result;
        }
    }

    public function testResourcePreviewAndAutomaticThreads(): void
    {
        $runner = new VodTranscoder(threads: 3, maxEncoderThreads: 5, isolateHighest: true,
            memoryStagingBytes: 4099, autoThreads: true, maxInputPixels: 230400);
        $plan = $this->plan();
        $preview = $runner->resources($plan);
        self::assertSame(230400, $preview['inputPixels']);
        self::assertSame(288000, $preview['outputPixels']);
        self::assertSame(['low' => 1, 'high' => 2, 'zh' => 1, 'en' => 1], $preview['encoderThreads']);
        self::assertSame(['low' => 160000, 'high' => 360000, 'zh' => 51200, 'en' => 51200], $preview['nominalFragmentBytes']);
        self::assertSame(3200000, $preview['fragmentMicros']);
        self::assertSame(1024, $preview['memoryBytesPerPipe']);
        self::assertSame('high', $preview['isolatedTrack']);
        self::assertSame(2, $preview['encoderProcesses']);
        $result = $runner->run($plan, $this->sink());
        self::assertSame($preview['encoderProcesses'], $result['encoderProcesses']);
        self::assertCount(4, $result['receipts']);
        $equal = TranscodePlan::create('same')->source($this->path)->video('a', 'h264', 180, 300000)
            ->video('b', 'hevc', 180, 300000)->video('c', 'h264', 180, 300000);
        self::assertSame(['a' => 2, 'b' => 2, 'c' => 1], $runner->resources($equal)['encoderThreads']);
        $limited = new VodTranscoder(maxEncoderThreads: 4, autoThreads: true);
        self::assertSame(['a' => 1, 'b' => 2, 'c' => 1], $limited->resources($equal)['encoderThreads']);
        $capped = new VodTranscoder(threads: 2, maxEncoderThreads: 64, autoThreads: true);
        self::assertSame(['a' => 2, 'b' => 2, 'c' => 2], $capped->resources($equal)['encoderThreads']);
        $audio = TranscodePlan::create('only')->source($this->path)->audio('en', 1, 'en');
        $preview = $runner->resources($audio);
        self::assertSame(0, $preview['inputPixels']);
        self::assertSame(0, $preview['outputPixels']);
        self::assertSame(['en' => 1], $preview['encoderThreads']);
        self::assertNull($preview['isolatedTrack']);
        self::assertSame(1, $preview['encoderProcesses']);
        $fixed = (new VodTranscoder(sharedDecode: false, ffmpeg: '/usr/bin/false'))->resources($plan);
        self::assertSame(4, $fixed['encoderProcesses']);
        self::assertSame(['low' => 2, 'high' => 2, 'zh' => 1, 'en' => 1], $fixed['encoderThreads']);
    }

    public function testHybridBudgetsAndSingleVideoFallback(): void
    {
        $sink = $this->sink();
        $runner = new VodTranscoder(maxProcesses: 1, isolateHighest: true);
        try {
            $runner->run($this->plan(), $sink);
            self::fail('Expected process budget rejection');
        } catch (\InvalidArgumentException $error) {
            self::assertSame(2, $sink->blocked);
        }
        $plan = TranscodePlan::create('one')->source($this->path)->video('v', 'h264', 180, 400000);
        self::assertSame(1, $runner->run($plan, $sink)['encoderProcesses']);
        $this->expectException(\InvalidArgumentException::class);
        new VodTranscoder(stagingBytes: 1024, memoryStagingBytes: 1025);
    }

    public function testSharedMediaBackpressureWithDefaultThreads(): void
    {
        $sink = $this->sink();
        $sink->blocked = 0;
        $accepted = $waits = 0;
        $result = (new VodTranscoder(memoryStagingBytes: 2097152))->runExperimentalProtected($this->plan(), $sink,
            new KeyMaterial(random_bytes(32)), progress: static function () use (&$accepted, $sink) {
                if (++$accepted === 1) $sink->blocked = 2;
            }, wait: static function () use (&$accepted, &$waits) {
                self::assertSame(1, $accepted);
                ++$waits;
                usleep(50000);
            });
        self::assertSame(2, $waits);
        self::assertSame(8, $accepted);
        self::assertSame(1, $result['descriptorRevision']);
        self::assertCount(5, $result['receipts']);
    }

    public function testProtectedAudioOnly(): void
    {
        $plan = TranscodePlan::create('music')->source($this->path)->audio('en', 2, 'en')->groupByBytes(10000)->segmentDuration(1);
        $result = (new VodTranscoder())->runExperimentalProtected($plan, $this->sink(), new KeyMaterial(random_bytes(32)), ['test' => true], 2);
        self::assertSame('music/meta.bin', $result['descriptorRef']);
        self::assertArrayHasKey('music/meta.bin', $result['receipts']);
        self::assertSame(UnitProtector::PROFILE, $result['index']->profile());
        self::assertCount(4, $result['index']->tracks()['en']['segments']);
    }

    public function testFrameRateAndExplicitStream(): void
    {
        $plan = TranscodePlan::create('fps')->source($this->path, 0)->frameRate(30000, 1001)
            ->video('v', 'h264', 180, 500000)->segmentDuration(2)->singleFile();
        $runner = new VodTranscoder();
        $preview = $runner->resources($plan);
        self::assertSame(2002000, $preview['fragmentMicros']);
        self::assertSame(['v' => 125125], $preview['nominalFragmentBytes']);
        $track = $runner->run($plan, $this->sink())['index']->tracks()['v'];
        self::assertSame(30000, $track['timescale']);
        self::assertSame([60060, 47047], array_column($track['segments'], 'durationTicks'));
    }

    public function testSharedAbort(): void
    {
        foreach (['cancel', 'budget', 'timeout', 'callback', 'exit'] as $case) {
            $sink = $this->sink();
            $runner = new VodTranscoder($case === 'budget' ? 64 : 2097152, $case === 'timeout' ? 1 : 30,
                ffmpeg: $case === 'exit' ? '/usr/bin/false' : 'ffmpeg');
            try {
                $runner->run($this->plan(), $sink, static fn () => $case === 'cancel' && $sink->blocked < 2,
                    static function () use ($case) { if ($case === 'callback') throw new \RuntimeException('callback'); },
                    static function () use ($case) { if ($case === 'timeout') usleep(1100000); });
                self::fail('Expected failure: '.$case);
            } catch (\RuntimeException | \LengthException $e) {
                self::assertSame(1, $sink->aborts, $e->getMessage());
                if ($case === 'exit') self::assertMatchesRegularExpression('/unsuccessfully|unsupported fMP4 box: ftyp/', $e->getMessage());
                else self::assertStringContainsString(['cancel' => 'cancelled', 'timeout' => 'timed out'][$case] ?? $case, $e->getMessage());
            }
        }
    }

    public function testOverlappedPreflightDoesNotDeliverOnFailure(): void
    {
        if (!function_exists('posix_kill')) self::markTestSkipped('POSIX PID check required.');
        $wrapper = tempnam(sys_get_temp_dir(), 'vod-overlap-');
        $probe = tempnam(sys_get_temp_dir(), 'vod-gate-');
        $plan = TranscodePlan::create('rev')->source($this->path)->segmentDuration(3.2)
            ->video('copy', 'h264', 360, 5000000, copy: true)->video('low', 'h264', 180, 400000)
            ->audio('a', 1, 'en', channels: 1, copy: true);
        try {
            file_put_contents($wrapper, "#!/bin/sh\necho \$\$ > \"\$0.pid\"\nexec ffmpeg \"\$@\"\n");
            chmod($wrapper, 0700);
            $pidFile = escapeshellarg($wrapper.'.pid');
            file_put_contents($probe, "#!/bin/sh\ncase \"\$*\" in *packet=stream_index,*)\n"
                ."i=0; while [ ! -s $pidFile ]; do i=\$((i+1)); [ \$i -lt 200 ] || exit 1; sleep 0.01; done;; esac\nexec ffprobe \"\$@\"\n");
            chmod($probe, 0700);
            foreach ([false, true] as $cancel) {
                $sink = $this->sink();
                $runner = new VodTranscoder(ffmpeg: $wrapper, ffprobe: $probe, overlapPreflight: true);
                try {
                    $runner->run($plan, $sink, static fn () => $cancel && is_file($wrapper.'.pid'));
                    self::fail('Invalid copy must fail before delivery.');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString($cancel ? 'cancelled' : 'GOP', $error->getMessage());
                    self::assertFileExists($wrapper.'.pid');
                }
                self::assertSame(2, $sink->blocked);
                self::assertSame(0, $sink->aborts);
                $pid = (int) file_get_contents($wrapper.'.pid');
                self::assertGreaterThan(1, $pid);
                self::assertFalse(posix_kill($pid, 0));
                unlink($wrapper.'.pid');
            }
        } finally {
            unlink($probe);
            unlink($wrapper);
            if (is_file($wrapper.'.pid')) unlink($wrapper.'.pid');
        }
    }

    public function testSharedChildReapedWhileBlocked(): void
    {
        if (!function_exists('posix_kill')) self::markTestSkipped('POSIX PID check required.');
        $wrapper = tempnam(sys_get_temp_dir(), 'vod-child-');
        try {
            file_put_contents($wrapper, "#!/bin/sh\necho \$\$ >> \"\$0.pid\"\nexec ffmpeg \"\$@\"\n");
            chmod($wrapper, 0700);
            $sink = $this->sink();
            try {
                (new VodTranscoder(ffmpeg: $wrapper, isolateHighest: true, memoryStagingBytes: 2097152))->run($this->plan(), $sink,
                    static fn () => $sink->blocked < 2);
                self::fail('Expected cancellation');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('cancelled', $error->getMessage());
            }
            $pids = file($wrapper.'.pid', FILE_IGNORE_NEW_LINES);
            self::assertCount(2, array_unique($pids));
            foreach ($pids as $pid) {
                self::assertGreaterThan(1, (int) $pid);
                self::assertFalse(posix_kill((int) $pid, 0));
            }
        } finally {
            unlink($wrapper);
            if (is_file($wrapper.'.pid')) unlink($wrapper.'.pid');
        }
    }

    public function testEncoderKilledDuringBackpressure(): void
    {
        if (!function_exists('posix_kill')) self::markTestSkipped('POSIX PID check required.');
        $wrapper = tempnam(sys_get_temp_dir(), 'vod-crash-');
        $sink = $this->sink();
        $queue = new TranscodeScheduler(new TranscodeBudget(1, 1, 8, 0, 0, 536870912, 67108864));
        $idle = $queue->status();
        $pid = 0;
        try {
            // Keep the process alive even if the short fixture fits in the pipe buffers.
            file_put_contents($wrapper, "#!/bin/sh\necho \$\$ > \"\$0.pid\"\nexec ffmpeg -re \"\$@\"\n");
            chmod($wrapper, 0700);
            $runner = new VodTranscoder(timeoutSeconds: 15, ffmpeg: $wrapper);
            $plan = $this->plan();
            $queue->enqueue('crash', $runner->resources($plan, reuseForRun: true), 536870912, 2);
            $queue->runNext(static function ($execution) use ($runner, $plan, $sink, $wrapper, &$pid) {
                $runner->run($plan, $sink, [$execution, 'cancelled'],
                    wait: static function () use ($wrapper, &$pid, $sink) {
                        $sink->blocked = 1;
                        if (!$pid) {
                            $pid = (int) file_get_contents($wrapper.'.pid');
                            self::assertGreaterThan(1, $pid);
                            self::assertTrue(posix_kill($pid, 9));
                        }
                        usleep(10000);
                    });
            });
            self::fail('Expected encoder failure');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('exited unsuccessfully', $error->getMessage());
            self::assertSame($idle, $queue->status());
            self::assertSame(1, $sink->aborts);
            self::assertSame([], $sink->receipts());
            self::assertFalse(posix_kill($pid, 0));
        } finally {
            unlink($wrapper);
            if (is_file($wrapper.'.pid')) unlink($wrapper.'.pid');
        }
    }

    public function testObjectWriteFailsWithinIsolatedFileLimit(): void
    {
        if (!function_exists('posix_setrlimit') || !function_exists('pcntl_signal')) {
            self::markTestSkipped('POSIX file limits and signals required.');
        }
        // Limit only this child PHP process after encoding starts. Never fill the host disk.
        $code = <<<'PHP'
        use FFMpeg\Format\Hls\Vod\{SealedObjectSink, TranscodePlan, VodTranscoder};
        require $argv[1];
        $sink = new class(8388608) extends SealedObjectSink {
            public int $aborts = 0;
            public function write(string $id, int $offset, string $bytes): void {
                if (!pcntl_signal(SIGXFSZ, SIG_IGN) || !posix_setrlimit(POSIX_RLIMIT_FSIZE, 1, 1)) exit(2);
                @parent::write($id, $offset, $bytes);
            }
            protected function submit(string $id, $stream): array { exit(3); }
            protected function discard(): void { ++$this->aborts; }
        };
        try {
            (new VodTranscoder())->run(TranscodePlan::create('rev')->source($argv[2])->video('low', 'h264', 180, 400000), $sink);
        } catch (RuntimeException $error) {
            if (str_contains($error->getMessage(), 'write failed') && $sink->aborts === 1 && !$sink->receipts()) exit(0);
            throw $error;
        }
        exit(4);
        PHP;
        $process = new Process([PHP_BINARY, '-r', $code, dirname(__DIR__, 3).'/vendor/autoload.php', $this->path]);
        self::assertSame(0, $process->run(), $process->getErrorOutput());
    }

    public function testInvalidRequestsNeverStartDelivery(): void
    {
        foreach ([new VodTranscoder(maxEncoderThreads: 5), new VodTranscoder(maxOutputPixels: 287999),
            new VodTranscoder(maxInputPixels: 230399), new VodTranscoder(maxEncoderThreads: 3, autoThreads: true)] as $runner) {
            $sink = $this->sink();
            try {
                $runner->run($this->plan(), $sink);
                self::fail('Expected resource limit');
            } catch (\LengthException $error) {
                self::assertSame(2, $sink->blocked);
            }
        }
        foreach ([$this->plan(), TranscodePlan::create('bad')->source($this->path)->audio('wrong', 0, 'zh'),
            TranscodePlan::create('bad')->source($this->path)->frameRate(25, 0)->video('v', 'h264', 180, 300000)] as $plan) {
            $sink = $this->sink();
            try {
                (new VodTranscoder(sharedDecode: false, maxProcesses: 1))->run($plan, $sink);
                self::fail('Invalid plan accepted');
            } catch (\InvalidArgumentException | \UnexpectedValueException $error) {
                self::assertSame(2, $sink->blocked);
            }
        }
    }
}
