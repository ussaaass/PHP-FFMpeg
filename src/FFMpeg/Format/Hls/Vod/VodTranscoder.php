<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\KeyMaterial;
use FFMpeg\Format\Hls\RunReport;
use Symfony\Component\Process\Process;

/** Trusted local, zero-origin media. The caller still owns publication and storage. */
final class VodTranscoder
{
    private FragmentedMp4Encoder $encoder;
    private ?VideoToolboxTrialFailed $failedTrial = null;
    private ?array $preview = null;

    public function __construct(private int $stagingBytes = 67108864, private float $timeoutSeconds = 3600,
        private bool $sharedDecode = true, private int $threads = 2, private int $maxProcesses = 4,
        private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe', private int $maxEncoderThreads = 64,
        private int $maxOutputPixels = 33554432, private bool $isolateHighest = false, private int $memoryStagingBytes = 0,
        private bool $autoThreads = false, private int $maxInputPixels = PHP_INT_MAX, private bool $overlapPreflight = false,
        private string $videoBackend = 'software', private int $maxHardwareEncoders = 64)
    {
        if (!in_array($videoBackend, ['software', 'videotoolbox', ...VideoToolbox::DECODE_BACKENDS], true)) throw new \InvalidArgumentException('Unknown video backend.');
        if ($maxHardwareEncoders < 0 || $maxHardwareEncoders > 64) throw new \InvalidArgumentException('Invalid hardware encoder budget.');
        if ($threads < 1 || $threads > 64 || $maxProcesses < 1 || $maxProcesses > 64 || $ffprobe === ''
            || $maxEncoderThreads < 1 || $maxOutputPixels < 1 || $maxInputPixels < 1 || ($isolateHighest && !$sharedDecode)
            || $memoryStagingBytes < 0 || $memoryStagingBytes > $stagingBytes) {
            throw new \InvalidArgumentException('Invalid transcoder resources.');
        }
        $this->encoder = new FragmentedMp4Encoder($stagingBytes, $timeoutSeconds, $ffmpeg);
    }

    /** Actual eight-frame smoke tests; no capacity reservation. */
    public function probeVideoToolbox(): array
    {
        return array_map(static fn (array $trial): bool => $trial['passed'], $this->probeVideoToolboxDetails());
    }

    /** @return array<string, array{passed: bool, sessionStatus: ?int}> */
    public function probeVideoToolboxDetails(): array
    {
        $result = [];
        foreach (['h264', 'hevc'] as $codec) {
            $trial = new VideoToolbox($codec.'_videotoolbox', 'testsrc2=size=320x180:rate=25', 80, 400000, 1, 8);
            $passed = $trial->probe($this->ffmpeg, $this->timeoutSeconds);
            $result[$codec] = ['passed' => $passed, 'sessionStatus' => $trial->sessionStatus];
        }
        return $result;
    }

    /** Selected container and stream fields only. Stream indices are absolute; optional FFprobe fields may be absent. */
    public function probe(string $path): array
    {
        return $this->inspect($path)[1];
    }

    private function inspect(string $path): array
    {
        $path = realpath($path);
        if (!$path || !is_file($path) || !is_readable($path)) throw new \InvalidArgumentException('Local input required.');
        $fields = 'format=format_name,duration,size,bit_rate:stream=index,codec_type,codec_name,codec_tag_string,profile,level,'
            .'width,height,sample_aspect_ratio,pix_fmt,field_order,color_range,color_space,color_transfer,color_primaries,'
            .'avg_frame_rate,r_frame_rate,time_base,duration_ts,start_pts,bit_rate,channels,sample_rate,channel_layout,nal_length_size'
            .':stream_side_data=side_data_type,rotation:stream_disposition=attached_pic,default,forced:stream_tags=language,title';
        $probe = new Process([$this->ffprobe, '-v', 'error', '-protocol_whitelist', 'file', '-show_entries', $fields, '-of', 'json', $path]);
        $probe->setTimeout(min(30, $this->timeoutSeconds));
        if ($probe->run() !== 0 || $probe->getErrorOutput() !== '') throw new \UnexpectedValueException('Cannot probe input.');
        $info = json_decode($probe->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        if (empty($info['streams'])) throw new \UnexpectedValueException('No media streams.');
        return [$path, $info];
    }

    /** @param array<string,array{codec:string,height:int,bitrate:int|'auto'}> $renditions Ordered video targets keyed by track ID. */
    public function ladder(string $versionId, string $path, array $renditions, ?int $videoStream = null): TranscodePlan
    {
        [$path, $info] = $this->inspect($path);
        $source = null;
        foreach ($info['streams'] as $stream) {
            if (($stream['codec_type'] ?? '') !== 'video' || !empty($stream['disposition']['attached_pic'])) continue;
            if ($videoStream === null || $stream['index'] === $videoStream) { $source = $stream; break; }
        }
        if (($source['height'] ?? 0) < 1 || ($source['width'] ?? 0) < 1 || !TranscodeCompiler::isSdrCandidate($source)) {
            throw new \UnexpectedValueException('Expected SDR video for automatic renditions.');
        }
        $plan = TranscodePlan::create($versionId)->source($path, $source['index']);
        $seen = [];
        foreach ($renditions as $id => $target) {
            if (!is_string($id) || !is_array($target) || count($target) !== 3 || !is_string($target['codec'] ?? null)
                || !is_int($target['height'] ?? null) || (!is_int($target['bitrate'] ?? null) && ($target['bitrate'] ?? null) !== 'auto')) {
                throw new \InvalidArgumentException('Expected named codec, height and bitrate targets.');
            }
            $height = $target['height'];
            $codec = $target['codec'];
            if ($height > $source['height'] || isset($seen[$codec][$height])) continue;
            $rate = $target['bitrate'] === 'auto' ? $this->estimateRate($source, $codec, $height) : $target['bitrate'];
            $plan->video($id, $codec, $height, $rate);
            $seen[$codec][$height] = true;
        }
        if (!$seen) throw new \InvalidArgumentException('No eligible video renditions.');
        return $plan;
    }

    private function estimateRate(array $source, string $codec, int $height): int
    {
        [$num, $den] = array_map('intval', explode('/', $source['avg_frame_rate'] ?? '') + [1 => 0]);
        if ($num < 1 || $num > 1000000 || $den < 1 || $den > $num || $num > 240 * $den || $height < 16 || $height > 8192) {
            throw new \InvalidArgumentException('Invalid geometry or source rate for automatic bitrate.');
        }
        $width = (new TranscodeCompiler())->width($source, $height);
        // Initial average bitrate in bits per pixel per frame, capped by a comparable source average.
        $divisor = 100 * $den;
        $rate = intdiv($width * $height * $num * ($codec === 'hevc' ? 7 : 10) + $divisor - 1, $divisor);
        $average = (int) ($source['bit_rate'] ?? 0);
        if ($average > 0 && $codec === ($source['codec_name'] ?? null)) $rate = min($rate, $average);
        return max(64000, min(1000000000, $rate));
    }

    /** @param null|callable(string,int,int):void $progress Accepted track ID, sequence and fragment bytes. */
    public function run(TranscodePlan $plan, DeliverySink $sink, ?callable $cancelled = null,
        ?callable $progress = null, ?callable $wait = null, ?RecoveryJournal $journal = null, ?RunReport $report = null): array
    {
        return $this->execute($plan, $sink, null, [], 1, $cancelled, $progress, $wait, $journal, $report);
    }

    /** Opt-in policy for clear VOD. Hardware policies use the explicitly configured video backend. */
    public function runWithPolicy(TranscodePlan $plan, DeliverySink $sink, string $policy, TranscodeBudget $budget,
        string $id, int $workingSetBytes, int $extraCpuSlots, EncodingReport $report, ?callable $cancelled = null,
        ?callable $progress = null, ?callable $wait = null, ?RecoveryJournal $journal = null): array
    {
        if (!in_array($policy, ['software', 'hardware_required', 'hardware_preferred'], true)) {
            throw new \InvalidArgumentException('Unknown encoding policy.');
        }
        $backend = $policy === 'software' ? 'software' : $this->videoBackend;
        if ($backend === 'software' && $policy !== 'software') throw new \InvalidArgumentException('Select a hardware backend.');
        $report->begin($policy, $backend);
        $check = $this->deadline($cancelled);
        $spec = $plan->definition();
        $identity = $this->identity($spec['path']);
        foreach (array_unique([$backend, 'software']) as $candidate) {
            if ($check()) throw new \RuntimeException('Transcoding cancelled.');
            if ($plan->definition() !== $spec || $identity !== $this->identity($spec['path'])) {
                throw new \RuntimeException('Plan or source changed.');
            }
            $worker = clone $this;
            $worker->videoBackend = $candidate;
            $worker->failedTrial = null;
            $worker->encoder = clone $this->encoder;
            $resources = $worker->previewResources($plan, true, $check);
            if ($check()) throw new \RuntimeException('Transcoding cancelled.');
            if ($plan->definition() !== $spec || $identity !== $this->identity($spec['path'])) {
                throw new \RuntimeException('Plan or source changed during preview.');
            }
            if ($candidate !== 'software' && empty($resources['hardwareEncoders'])) {
                throw new \InvalidArgumentException('Hardware policy requires encoded video.');
            }
            $report->requestAdmission($candidate);
            $cost = $budget->cost($id, $resources, $workingSetBytes, $extraCpuSlots);
            if (!$budget->tryAcquire($id, $resources, $workingSetBytes, $extraCpuSlots)) {
                throw new \RuntimeException('Encoding capacity unavailable.');
            }
            try {
                $attempt = $report->attempt($candidate, $cost);
                return $worker->run($plan, $sink, $check, $progress, $wait, $journal, $attempt);
            } catch (VideoToolboxTrialFailed $error) {
                // An exception from a callback cannot authorize replay, even with the same type.
                if ($error !== $worker->failedTrial) throw $error;
                $report->rejected($error);
                if ($check()) throw new \RuntimeException('Transcoding cancelled.', 0, $error);
                if ($policy !== 'hardware_preferred' || $candidate !== 'videotoolbox'
                    || !in_array($error->sessionStatus, [-12908, -12915], true)
                    || ($journal && !$journal->isFresh())) throw $error;
            } finally {
                $budget->release($id);
            }
        }
        throw new \LogicException('Encoding attempts exhausted.');
    }

    public function runExperimentalProtected(TranscodePlan $plan, DeliverySink $sink, KeyMaterial $key,
        array $custom = [], int $revision = 1, ?callable $cancelled = null, ?callable $progress = null,
        ?callable $wait = null, ?RecoveryJournal $journal = null, ?RunReport $report = null): array
    {
        return $this->execute($plan, $sink, $key, $custom, $revision, $cancelled, $progress, $wait, $journal, $report);
    }

    /**
     * Probe a snapshot without reserving resources. Nominal fragment sizes exclude container overhead and bitrate variation.
     * @return array{inputPixels:int,outputPixels:int,encoderThreads:array<string,int>,nominalFragmentBytes:array<string,int>,
     *     fragmentMicros:int,encoderProcesses:int,isolatedTrack:?string,stagingBytes:int,memoryBytesPerPipe:int,
     *     hardwareEncoders?:array<string,string>,hardwareDecodeProcesses?:int,copyFallbacks?:array<string,string>}
     */
    public function resources(TranscodePlan $plan, bool $reuseForRun = false): array
    {
        return $this->previewResources($plan, $reuseForRun, $this->deadline(null));
    }

    private function previewResources(TranscodePlan $plan, bool $reuseForRun, callable $check): array
    {
        $this->preview = null;
        $spec = $plan->definition();
        $identity = $reuseForRun ? $this->identity($spec['path']) : null;
        $prepared = $this->prepare($spec, $check);
        if ($reuseForRun) {
            if ($identity !== $this->identity($spec['path'])) throw new \RuntimeException('Input changed during preview.');
            $this->preview = compact('spec', 'identity', 'prepared');
        }
        return $prepared['resources'];
    }

    /** Advisory copy-first preflight. Does not change the caller's plan or populate the execution preview. */
    public function explain(TranscodePlan $plan, ?array $targetCodecs = null, ?array $inventory = null): array
    {
        $encoders = $inventory['encoders'] ?? null;
        foreach ([$targetCodecs, $encoders] as $names) {
            if ($names === null) continue;
            if (!is_array($names) || array_values($names) !== $names || array_filter($names, 'is_string') !== $names) {
                throw new \InvalidArgumentException('Expected a list of codec or encoder names.');
            }
        }
        $spec = $plan->definition();
        foreach ($spec['outputs'] as $id => $output) {
            if (empty($output['copy'])) $spec['outputs'][$id] += ['copy' => true, 'preferCopy' => true];
        }
        $prepared = $this->prepare($spec, $this->deadline(null), advisory: true);
        $resources = $prepared['resources'];
        $tracks = [];
        $copies = 0;
        foreach ($spec['outputs'] as $id => $output) {
            $codec = $output['codec'] ?? 'aac';
            $encoder = self::encoderName($prepared, $id);
            $copy = $encoder === 'copy';
            if ($copy) ++$copies;
            $supported = $targetCodecs === null ? null : in_array($codec, $targetCodecs, true);
            $listed = $copy || $encoders === null ? null : in_array($encoder, $encoders, true);
            $blockers = [];
            if ($supported === false) $blockers[] = 'target_codec';
            if ($listed === false) $blockers[] = 'encoder_missing';
            $tracks[$id] = [
                'action' => $copy ? 'copy' : 'encode', 'codec' => $codec, 'encoder' => $encoder,
                'reason' => $prepared['reasons'][$id] ?? 'copy_verified',
                'threads' => $resources['encoderThreads'][$id], 'targetSupported' => $supported,
                'encoderListed' => $listed, 'blockers' => $blockers,
            ];
        }
        $strategy = $copies === count($tracks) ? 'remux' : ($copies ? 'partial' : 'transcode');
        $publicResources = array_intersect_key($resources, array_flip([
            'encoderThreads', 'encoderProcesses', 'isolatedTrack', 'hardwareEncoders', 'hardwareDecodeProcesses',
        ]));
        if ($reasons = $prepared['reasons']) $publicResources['copyFallbackReasons'] = $reasons;
        return ['strategy' => $strategy, 'tracks' => $tracks, 'resources' => $publicResources];
    }

    private static function encoderName(array $prepared, string $id): string
    {
        $output = $prepared['compileArgs'][0]['outputs'][$id];
        return match (true) {
            isset($prepared['hardware'][$id]) => $prepared['hardware'][$id]->encoder,
            !empty($output['copy']) => 'copy',
            !isset($output['height']) => 'aac',
            $output['codec'] === 'h264' => 'libx264',
            default => 'libx265',
        };
    }

    /** A replacement guard only. Opt-in reuse requires an immutable file supplied by the caller. */
    private function identity(string $path): array
    {
        clearstatcache(true, $path);
        $resolved = realpath($path);
        if (!$resolved || !is_file($resolved) || !is_readable($resolved) || !($stat = stat($resolved))) {
            throw new \InvalidArgumentException('Local input required.');
        }
        return [$resolved, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']];
    }

    private function deadline(?callable $cancelled): callable
    {
        $started = hrtime(true);
        return function () use ($started, $cancelled): bool {
            if ((hrtime(true) - $started) / 1e9 >= $this->timeoutSeconds) throw new \RuntimeException('Transcoding timed out.');
            return $cancelled && $cancelled();
        };
    }

    private function schedule(array $spec): array
    {
        $threadCount = 0;
        $heights = [];
        foreach ($spec['outputs'] as $id => $output) {
            if (!is_string($id)) throw new \InvalidArgumentException('Expected a string track ID.');
            if (!empty($output['copy'])) continue;
            $threadCount += isset($output['height']) && !$this->autoThreads && $this->videoBackend === 'software' ? $this->threads : 1;
            if (isset($output['height'])) $heights[$id] = $output['height'];
        }
        if ($this->videoBackend !== 'software' && count($heights) > $this->maxHardwareEncoders) {
            throw new \LengthException('Hardware encoder budget exceeded.');
        }
        if ($threadCount > $this->maxEncoderThreads) throw new \LengthException('Encoder thread budget exceeded.');
        $isolated = $this->isolateHighest && count($heights) > 1 ? array_search(max($heights), $heights, true) : null;
        $processes = $this->sharedDecode ? 1 + (int) ($isolated !== null) : count($spec['outputs']);
        if (!$spec['outputs'] || $processes > $this->maxProcesses || PHP_INT_SIZE < 8 || PHP_OS_FAMILY === 'Windows') {
            throw new \InvalidArgumentException('Expected outputs within the process budget on 64-bit POSIX.');
        }
        return [$processes, $isolated];
    }

    private function prepare(array $spec, callable $check, bool $overlap = false, bool $advisory = false): array
    {
        [$processes, $isolated] = $this->schedule($spec);
        [$path, $info] = $this->inspect($spec['path']);
        $mp4 = in_array('mp4', explode(',', $info['format']['format_name'] ?? ''), true);
        $validator = new CopyProbe($this->ffprobe, $this->timeoutSeconds);
        $fallbacks = $reasons = [];
        $gate = null;
        while (true) {
            try {
                $compileArgs = [$spec, $path, $info['streams'], $this->threads, $this->sharedDecode, $this->maxOutputPixels,
                    $isolated, $this->maxInputPixels, $this->autoThreads ? $this->maxEncoderThreads : null, $this->videoBackend];
                [$release, $jobs, $prefix, $resources, $copies, $hardware] = (new TranscodeCompiler())->compile(...$compileArgs);
                $defer = $overlap && $copies && count($copies) < count($jobs);
                foreach ($copies as $id => $copy) {
                    if (!$mp4) throw new CopyIncompatible($id, 'Stream copy requires MP4 input.', 'container');
                    $output = $spec['outputs'][$id];
                    if ($advisory && !empty($output['preferCopy']) && (int) ($copy['source']['bit_rate'] ?? 0) <= 0) {
                        throw new CopyIncompatible($id, 'Unknown source average bandwidth.', 'unknown_bandwidth');
                    }
                    if (!empty($output['preferCopy']) && (int) ($copy['source']['bit_rate'] ?? 0) > $output['bitrate']) {
                        throw new CopyIncompatible($id, 'Source average exceeds requested copy bandwidth.', 'bandwidth');
                    }
                    if (!empty($output['preferCopy'])) $defer = false;
                }
                if ($defer) {
                    $gate = static fn () => $validator->check($path, $copies, $check);
                    $padding = [];
                } else {
                    $padding = $validator->check($path, $copies, $check);
                }
                break;
            } catch (CopyIncompatible $error) {
                $id = $error->track;
                if (empty($spec['outputs'][$id]['preferCopy'])) throw $error;
                unset($spec['outputs'][$id]['copy'], $spec['outputs'][$id]['preferCopy']);
                $fallbacks[$id] = $error->getMessage();
                $reasons[$id] = $error->reason;
                [$processes, $isolated] = $this->schedule($spec);
            }
        }
        if ($fallbacks) $resources['copyFallbacks'] = $fallbacks;
        $resources += ['encoderProcesses' => $processes, 'isolatedTrack' => $isolated, 'stagingBytes' => $this->stagingBytes,
            'memoryBytesPerPipe' => intdiv($this->memoryStagingBytes, count($jobs))];
        foreach ($hardware as $id => $output) $resources['hardwareEncoders'][$id] = $output->encoder;
        if ($hardware && in_array($this->videoBackend, VideoToolbox::DECODE_BACKENDS, true)) {
            $resources['hardwareDecodeProcesses'] = $this->sharedDecode ? $processes : count($hardware);
        }
        return compact('release', 'jobs', 'prefix', 'resources', 'padding', 'gate', 'hardware', 'compileArgs', 'reasons');
    }

    private function execute(TranscodePlan $plan, DeliverySink $sink, ?KeyMaterial $key, array $custom, int $revision,
        ?callable $cancelled, ?callable $progress, ?callable $wait, ?RecoveryJournal $journal, ?RunReport $report): array
    {
        $report?->begin('vod');
        try {
            return $this->transcode($plan, $sink, $key, $custom, $revision, $cancelled, $progress, $wait, $journal, $report);
        } catch (\Throwable $error) {
            $report?->fail($error);
            throw $error;
        }
    }

    private function transcode(TranscodePlan $plan, DeliverySink $sink, ?KeyMaterial $key, array $custom, int $revision,
        ?callable $cancelled, ?callable $progress, ?callable $wait, ?RecoveryJournal $journal, ?RunReport $report): array
    {
        $spec = $plan->definition();
        $preview = $this->preview;
        $this->preview = null;
        $check = $this->deadline($cancelled);
        if ($check()) throw new \RuntimeException('Transcoding cancelled.');
        if ($preview && $preview['spec'] === $spec) {
            if ($preview['identity'] !== $this->identity($spec['path'])) throw new \RuntimeException('Input changed since preview.');
            $prepared = $preview['prepared'];
        } else {
            $prepared = $this->prepare($spec, $check, $this->overlapPreflight);
        }
        ['release' => $release, 'jobs' => $jobs, 'prefix' => $prefix, 'resources' => $resources, 'padding' => $padding] = $prepared;
        $report?->stage('fingerprint');
        $journal?->verifySource($spec['path'], $check);
        if ($report) {
            $digest = $journal?->sourceSha256() ?? RunReport::fingerprint($spec['path'], $check);
            $report->stage('preflight', ['sourceSha256' => $digest]);
            $report->probe('ffmpeg', $this->ffmpeg, $this->timeoutSeconds);
            if ($check()) throw new \RuntimeException('Transcoding cancelled.');
            $report->probe('ffprobe', $this->ffprobe, $this->timeoutSeconds);
            if ($check()) throw new \RuntimeException('Transcoding cancelled.');
        }
        $pipeline = isset($resources['hardwareDecodeProcesses']);
        $groups = [];
        foreach ($prepared['hardware'] as $id => $output) {
            // An empty key groups outputs sharing the compiled input and filter graph.
            $shared = $pipeline && $prefix !== null && $id !== $resources['isolatedTrack'];
            $groups[$shared ? '' : $id][$id] = $jobs[$id];
        }
        foreach ($groups as $keyId => $group) {
            if ($check()) throw new \RuntimeException('Transcoding cancelled.');
            $output = $prepared['hardware'][array_key_first($group)];
            $passed = $pipeline ? $output->probePipeline($this->ffmpeg, $this->timeoutSeconds, $keyId === '' ? $prefix : [], $group)
                : $output->probe($this->ffmpeg, $this->timeoutSeconds);
            if ($check()) throw new \RuntimeException('Transcoding cancelled.');
            if (!$passed) {
                $this->failedTrial = new VideoToolboxTrialFailed(array_keys($group), $output->sessionStatus);
                throw $this->failedTrial;
            }
        }
        $resume = $journal?->resumeEncoding();
        $encoding = [$spec, $prefix, $jobs, $this->ffmpeg];
        $legacy = null;
        if ($journal) {
            $jobs = self::recoveryJobs($jobs, $resources['encoderThreads']);
            if ($jobs !== $encoding[2]) {
                $legacy = $encoding;
                $encoding[2] = $jobs;
            }
        }
        $report?->stage('restore');
        $session = new PackagingSession($release, $sink, new FragmentProbe($this->ffprobe), $key, $custom, $revision, true, true,
            $prepared['hardware'], $journal, $encoding, $check, $legacy);
        if ($journal?->usesLegacyEncoding()) $jobs = $legacy[2];
        if ($report) {
            foreach ($spec['outputs'] as $id => $_) $positions[$id] = $session->cursor($id)['nextSequence'];
        }
        $isolated = $resources['isolatedTrack'];
        if ($resume) {
            [, $jobs, $prefix, $restartInfo] = (new TranscodeCompiler())->compile(...array_merge($prepared['compileArgs'], [$session, $journal->seekVideo()]));
            if (!$journal->usesLegacyEncoding()) $jobs = self::recoveryJobs($jobs, $resources['encoderThreads']);
            if ($journal->seekVideo()) $resources['videoSeekSeconds'] = $restartInfo['videoSeekSeconds'];
            if ($isolated !== null && !isset($jobs[$isolated])) $isolated = null;
            if ($isolated !== null && count($jobs) === 1) $prefix = null;
            $resources['encoderProcesses'] = !$jobs ? 0 : ($prefix === null ? count($jobs) : 1 + (int) ($isolated !== null));
            if ($check()) throw new \RuntimeException('Transcoding cancelled.');
        }
        if ($report) {
            $tracks = [];
            foreach ($spec['outputs'] as $id => $output) {
                $args = $jobs[$id]['arguments'] ?? [];
                $encoder = $args ? self::encoderName($prepared, $id) : 'completed';
                $tracks[] = [
                    'requested' => array_intersect_key($output, array_flip(['codec', 'height', 'bitrate', 'copy', 'preferCopy',
                        'stream', 'sampleRate', 'channels', 'default'])),
                    'encoder' => $encoder,
                    'resolution' => $release->tracks()[$id]['resolution'] ?? null,
                    'timescale' => $release->tracks()[$id]['timescale'],
                    'threads' => $args ? $resources['encoderThreads'][$id] : 0,
                    'syncLookaheadDisabled' => in_array('sync-lookahead=0', $args, true),
                    'copyFallback' => $prepared['reasons'][$id] ?? null,
                    'isolated' => $isolated === $id,
                    'nextSequence' => $positions[$id],
                    'firstSequence' => $jobs[$id]['firstSequence'] ?? null,
                    'seekSeconds' => $resources['videoSeekSeconds'][$id] ?? null,
                ];
            }
            $report->stage('encode', ['settings' => [
                'plan' => array_intersect_key($spec, array_flip(['videoStream', 'fps', 'micros', 'layout', 'limit', 'join'])),
                'descriptorRevision' => $key ? $revision : null, 'threads' => $this->threads, 'autoThreads' => $this->autoThreads,
                'maxEncoderThreads' => $this->maxEncoderThreads, 'sharedDecode' => $this->sharedDecode, 'backend' => $this->videoBackend,
                'fragmentMicros' => $resources['fragmentMicros'], 'processes' => $resources['encoderProcesses'],
                'journal' => (bool) $journal, 'resumeEncoding' => (bool) $resume, 'seekVideo' => $journal?->seekVideo() ?? false,
                'legacyEncoding' => $journal?->usesLegacyEncoding() ?? false, 'tracks' => $tracks,
            ]]);
        }
        $peak = !$jobs ? 0 : $this->encoder->runPipes($session, $jobs, $prefix, $check, $wait, $progress, $isolated,
            $this->memoryStagingBytes, $padding, $prepared['gate']);
        $report?->stage('finish');
        $result = $session->finish(0, true) + ['peakStagingBytes' => $peak, 'encoderProcesses' => $resources['encoderProcesses']]
            + array_intersect_key($resources, ['copyFallbacks' => true, 'videoSeekSeconds' => true]);
        if ($report) {
            $counts = [];
            foreach ($spec['outputs'] as $id => $_) $counts[] = count($result['index']->tracks()[$id]['segments']);
            $report->complete(['segments' => $counts, 'receipts' => array_values($result['receipts'])]);
        }
        return $result;
    }

    private static function recoveryJobs(array $jobs, array $threads): array
    {
        foreach ($jobs as $id => $job) {
            if ($threads[$id] > 1 && in_array('libx264', $job['arguments'], true)) {
                // Avoid asynchronous lookahead variance while retaining frame threading.
                array_push($jobs[$id]['arguments'], '-x264-params', 'sync-lookahead=0');
            }
        }
        return $jobs;
    }
}
