<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\{EncodingReport, SealedObjectSink, TranscodeBudget, TranscodePlan, VodTranscoder};
use FFMpeg\Inspection\VideoQualityComparator;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

function command(array $args): string
{
    $process = new Process($args);
    $process->setTimeout(3600)->start();
    try {
        while ($process->isRunning()) {
            if (!empty($GLOBALS['stopRequested'])) throw new RuntimeException('cancelled');
            $process->checkTimeout();
            usleep(20000);
        }
        if (!$process->isSuccessful()) throw new RuntimeException('tool_exit');
        return $process->getOutput();
    } finally {
        if ($process->isRunning()) $process->stop(1);
    }
}

require_once __DIR__.'/SegmentAudit.php';
require_once __DIR__.'/Acceptance.php';

use F20\{SegmentAudit, Acceptance, WallReport};
use FFMpeg\Format\Hls\Vod\VideoToolboxTrialFailed;

function emit(array $data): void
{
    $line = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
    if (fwrite(STDOUT, $line) !== strlen($line) || !fflush(STDOUT)) throw new RuntimeException('output_write');
}

function evidenceError(Throwable $error): string
{
    return match (true) {
        $error instanceof VideoToolboxTrialFailed => 'trial_rejected',
        $error instanceof Symfony\Component\Process\Exception\ProcessTimedOutException => 'process_timeout',
        $error instanceof Symfony\Component\Process\Exception\ProcessFailedException => 'decode_or_probe_failed',
        $error instanceof LengthException => 'quota_exceeded',
        $error instanceof InvalidArgumentException => 'invalid_parameters',
        $error instanceof UnexpectedValueException && preg_match('/^[a-z0-9_]+$/D', $error->getMessage()) => $error->getMessage(),
        $error instanceof UnexpectedValueException => 'container_or_idr_invalid',
        default => 'execution_error',
    };
}

function auditTracks(array $tracks, array &$row, int $frames, bool $hardware): void
{
    $cuts = [];
    foreach ($tracks as $id => $track) {
        $scale = $track['timescale'];
        $segments = $track['segments'];
        $durations = array_column($segments, 'durationTicks');
        $row['timeline'][$id] = [$scale, $durations];
        $expected = $frames * $scale;
        $cursor = 0;
        foreach ($segments as $i => $fragment) {
            if ($fragment['presentationStartTicks'] !== $cursor || $fragment['durationTicks'] <= 0) {
                $row['issues'][] = $id.'.manifest_gap';
            }
            $cursor += $fragment['durationTicks'];
            if ($id === 'en' && abs(25 * $cursor - min($frames, 80 * ($i + 1)) * $scale) > 1024 * 25) {
                $row['issues'][] = 'audio_drift';
            }
        }
        if ($cursor * 25 !== $expected || $track['durationTicks'] * 25 !== $expected) $row['issues'][] = $id.'.endpoint';
        if ($id === 'en') {
            $row['avAligned'] = !in_array('audio_drift', $row['issues'], true) && $cursor * 25 === $expected
                && count($segments) === intdiv($frames + 79, 80) && !in_array('en.manifest_gap', $row['issues'], true);
            $row['audio'] = ['segments' => count($segments), 'ticks' => $cursor, 'timescale' => $scale];
            continue;
        }
        $row['checks'][$id] = ['rendition' => $id, 'gop' => 80, 'expectedFrames' => $frames,
            'expectedKeyframes' => range(0, $frames - 1, 80), 'indexedSegments' => count($segments)];
        try {
            SegmentAudit::inspect($id.'.mp4', $track, $frames, $hardware, $row['checks'][$id]);
            $cuts[$id] = $row['checks'][$id]['segmentFrames'];
        } catch (Exception $error) {
            $row['issues'][] = $id.'.'.evidenceError($error);
            $row['checks'][$id]['exception'] = get_class($error);
        }
    }
    $row['renditionAlignmentMatched'] = isset($cuts['top']) && count($cuts) === count($tracks) - 1
        && (!isset($cuts['low']) || $cuts['low'] === $cuts['top']);
}

function quality(string $source, array &$row, int $frames): void
{
    if ($limit = Acceptance::qualityLimit($frames)) {
        $row['qualitySkipped'] = $limit;
        return;
    }
    try {
        $row['quality'] = (new VideoQualityComparator())->compare($source, 'top.mp4', 3200);
        $row['quality']['eligiblePair'] = false;
        $row['quality']['diagnostics'] = ['model' => $row['quality']['vmaf']['model'],
            'windowMs' => 3200, 'framePairing' => $row['quality']['alignment'],
            'scaling' => $row['quality']['scaling'], 'sameSource' => true];
    } catch (Exception $error) {
        $row['qualityRejected'] = match (true) {
            str_contains($error->getMessage(), 'content differs') => 'alignment_content',
            str_contains($error->getMessage(), 'Discontinuous') => 'frame_discontinuity',
            str_contains($error->getMessage(), 'duration') => 'duration',
            str_contains($error->getMessage(), 'SSIM') => 'required_filter_missing',
            str_contains($error->getMessage(), 'metric execution') => 'metric_execution',
            str_contains($error->getMessage(), 'oversized') => 'frame_probe_limit',
            str_contains($error->getMessage(), 'timelines or formats') => 'timeline_or_format_mismatch',
            str_contains($error->getMessage(), 'shift') => 'frame_shift',
            str_contains($error->getMessage(), 'color') => 'unsupported_color',
            str_contains($error->getMessage(), 'frame probe') => 'frame_probe',
            str_contains($error->getMessage(), 'pair') => 'frame_pairing',
            str_contains($error->getMessage(), '18000') => 'invalid_frame_or_limit',
            str_contains($error->getMessage(), 'unrotated') => 'video_format',
            default => 'f17_'.(new ReflectionClass($error))->getShortName(),
        };
        foreach ([$source, 'top.mp4'] as $file) {
            $row['formats'][] = json_decode(command(['ffprobe', '-v', 'error', '-select_streams', 'v:0',
                '-show_entries', 'stream=width,height,pix_fmt,color_range,color_space,color_transfer,color_primaries,time_base,start_time,duration',
                '-of', 'json', $file]), true, 64, JSON_THROW_ON_ERROR)['streams'][0];
        }
    }
}

function measure(string $source, int $height, string $codec, string $policy, int $rate, int $frames, bool $ladder, string $layout = 'shared', ?callable $cancelled = null): array
{
    $plan = TranscodePlan::create('bench')->source($source)->segmentDuration(3.2);
    if ($ladder && $layout === 'reversed') $plan->video('low', $codec, 360, 700000);
    $plan->video('top', $codec, $height, $rate);
    if ($ladder && $layout !== 'reversed') $plan->video('low', $codec, 360, 700000);
    $plan->audio('en', 1, 'en', true, channels: 1)->joinInit();
    $sink = new class(134217728) extends SealedObjectSink {
        protected function submit(string $objectId, $stream): array
        {
            $track = explode('/', $objectId)[1];
            $bytes = stream_get_contents($stream);
            if (file_put_contents($track.'.mp4', $bytes, FILE_APPEND) !== strlen($bytes)) throw new RuntimeException('Capture failed.');
            return ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
        protected function discard(): void {}
    };
    $report = new EncodingReport();
    $budget = new TranscodeBudget(1, 4, 16, 3, 0, 268435456, 134217728);
    $worker = new VodTranscoder(sharedDecode: $layout !== 'separate', isolateHighest: $layout === 'isolated',
        videoBackend: 'videotoolbox');
    $row = ['issues' => [], 'expectedFrames' => $frames, 'inputSeconds' => $frames / 25, 'layout' => $layout];
    $start = hrtime(true);
    try {
        $result = $worker->runWithPolicy($plan, $sink, $policy, $budget, 'bench', 67108864, 1, $report, $cancelled);
        $row['wallSeconds'] = (hrtime(true) - $start) / 1e9;
        $row['deliveryVerified'] = $result['receipts'] && $result['receipts'] === $sink->receipts();
        foreach ($result['index']->tracks() as $id => $track) {
            $offset = 0;
            foreach (array_merge([$track['init']], $track['segments']) as $part) {
                $receipt = $result['receipts'][$part['objectId']] ?? [];
                if ($part['offsetBytes'] + $part['lengthBytes'] > ($receipt['lengthBytes'] ?? 0)) {
                    $row['deliveryVerified'] = false;
                }
                $offset += $part['lengthBytes'];
            }
            if ($offset !== filesize($id.'.mp4')) $row['deliveryVerified'] = false;
        }
        $data = $report->jsonSerialize();
        $seconds = $data['encodeMs'] / 1000;
        if ($seconds <= 0) throw new RuntimeException('encode_timer');
        $bytes = filesize('top.mp4');
        $row += ['bytes' => $bytes, 'bps' => 8 * $bytes * 25 / $frames, 'fps' => $frames / $seconds,
            'speed' => $frames / 25 / $seconds, 'packagedSha256' => hash_file('sha256', 'top.mp4')];
        auditTracks($result['index']->tracks(), $row, $frames, $data['actualBackend'] === 'videotoolbox');
        if (!$ladder) quality($source, $row, $frames);
    } catch (Exception $error) {
        $row['rejected'] = get_class($error);
        $row['errorCode'] = evidenceError($error);
        $row['issues'][] = $row['errorCode'];
    } finally {
        $row['auditWallSeconds'] = (hrtime(true) - $start) / 1e9;
        $row['wallSeconds'] ??= (hrtime(true) - $start) / 1e9;
        $row['budgetReleased'] = $budget->available() === $budget->limits();
        $row['remainingJobs'] = $budget->available()['jobs'];
        $row['remainingHardwareSlots'] = $budget->available()['hardwareEncoders'];
        if (!$row['budgetReleased']) $row['issues'][] = 'budget_leak';
        $row['receipts'] = count($sink->receipts());
        $row['execution'] = $report->jsonSerialize();
        foreach (['top', 'low', 'en'] as $id) if (is_file($id.'.mp4')) unlink($id.'.mp4');
    }
    return $row;
}

function sourceClip(int $height, string $scene, int $frames): string
{
    $size = intdiv($height * 16, 9).'x'.$height;
    $input = match ($scene) {
        'static' => "smptebars=size=$size:rate=25",
        'texture' => "testsrc2=size=$size:rate=25,noise=alls=12:allf=t+u:all_seed=123",
        'motion' => "testsrc2=size=$size:rate=25",
    };
    command(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', $input, '-f', 'lavfi', '-i', 'sine=sample_rate=48000',
        '-t', (string) ($frames / 25), '-pix_fmt', 'yuv420p', '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '0',
        '-colorspace', 'bt709', '-color_primaries', 'bt709', '-color_trc', 'bt709', '-color_range', 'tv',
        '-c:a', 'aac', 'source.mp4']);
    return hash_file('sha256', 'source.mp4');
}

function workload(string $mode): array
{
    $ladder = str_ends_with($mode, 'ladder');
    $policy = match ($mode) {
        'ladder', 'reverse_ladder', 'separate_ladder', 'isolated_ladder', 'hardware_rate_adjusted' => 'hardware_required',
        'software_ladder' => 'software',
        default => $mode,
    };
    $layout = match ($mode) {
        'reverse_ladder' => 'reversed', 'separate_ladder' => 'separate',
        'isolated_ladder' => 'isolated', default => 'shared',
    };
    return [$policy, $ladder, $layout];
}

function observation(array $case, int $target, int $frames, string $profile, bool $strict, ?array $reference,
    ?callable $cancelled = null): array
{
    ['height' => $height, 'codec' => $codec, 'mode' => $mode] = $case;
    [$policy, $ladder, $layout] = workload($mode);
    $row = $case + compact('target', 'policy') + measure('source.mp4', $height, $codec, $policy, $target,
        $frames, $ladder, $layout, $cancelled);
    $row['aligned'] = $mode === 'software' || (isset($reference['timeline'], $row['timeline'])
        && $reference['timeline']['top'] === ($row['timeline']['top'] ?? null)
        && $reference['timeline']['en'] === ($row['timeline']['en'] ?? null));
    if ($mode !== 'software' && isset($row['timeline']) && !$reference) $row['issues'][] = 'no_valid_reference';
    if (isset($row['checks']['top']['payloadBps']) && in_array($mode, ['hardware_required', 'hardware_rate_adjusted'], true)
        && isset($reference['checks']['top']['payloadBps'])) {
        $bps = $row['checks']['top']['payloadBps'];
        $base = $reference['checks']['top']['payloadBps'];
        $row['payloadRateDelta'] = $bps / $base - 1;
        $row['withinFivePercent'] = abs($bps - $base) * 100 <= $base * 5;
        $row['packagedRateDelta'] = $row['bps'] / $reference['bps'] - 1;
        $row['referencePayloadBps'] = $base;
    }
    if (isset($row['checks']['top']['strictGopMatched'])) {
        $row['strictGopMatched'] = !array_filter($row['checks'], static fn ($check) => empty($check['strictGopMatched']));
    }
    $row += Acceptance::classify($row, $profile, $strict);
    if (isset($row['quality'], $reference['quality'], $row['withinFivePercent'])) {
        $ref = $reference['quality'];
        $quality = &$row['quality'];
        $same = ($ref['format'] === $quality['format'] && $ref['vmaf'] === $quality['vmaf']
            && $ref['ffmpeg'] === $quality['ffmpeg'] && $reference['referenceSha256'] === $row['referenceSha256']);
        $quality['eligiblePair'] = $same && $row['accepted'] && $reference['accepted']
            && $ref['alignment'] === 'neighbor_check' && $quality['alignment'] === 'neighbor_check'
            && $quality['vmaf']['status'] === 'measured' && $row['execution']['actualBackend'] === 'videotoolbox';
        if (!$same) $row['comparisonRejected'] = 'model_or_reference_changed';
        $row['pairStatus'] = match (true) {
            !$row['withinFivePercent'] => 'rate_unmatched',
            !$same => 'model_or_reference_changed',
            !$quality['eligiblePair'] => 'alignment_or_model_unverified',
            default => 'paired',
        };
        if ($quality['eligiblePair']) {
            foreach (['ssim', 'psnrDb', 'vmaf'] as $metric) {
                $a = $quality['overall'][$metric]['mean'];
                $b = $ref['overall'][$metric]['mean'];
                if (is_numeric($a) && is_numeric($b)) $row['difference'][$metric] = $a - $b;
            }
        }
    }
    return $row;
}

function scenarioIds(array $groups, array $modes): array
{
    $ids = [];
    foreach ($groups as $key => $_) foreach ($modes as $mode) $ids[] = $key.'/'.$mode;
    return $ids;
}

function scenarios(bool $matrix, int $repeat, bool $texture): array
{
    $jobs = [];
    $sizes = $texture ? [2160 => 16000000] : ($matrix ? [720 => 2500000, 1080 => 5000000, 2160 => 16000000] : [720 => 2500000]);
    $scenes = $texture ? ['texture'] : ($matrix ? ['static', 'motion', 'texture'] : ['motion']);
    foreach ($sizes as $height => $rate) foreach ($scenes as $scene) {
        foreach ($texture ? ['h264'] : ['h264', 'hevc'] as $codec) {
            for ($i = 1; $i <= $repeat; ++$i) {
                $jobs["$height/$scene/$codec/$i"] = compact('height', 'rate', 'scene', 'codec') + ['repeat' => $i];
            }
        }
    }
    return $jobs;
}

function sequence(array $groups, array $modes, int $frames, string $profile, bool $strict, bool $adjust): Generator
{
    $previous = null;
    foreach ($groups as $key => $case) {
        ['height' => $height, 'scene' => $scene, 'rate' => $rate] = $case;
        if ($previous !== [$height, $scene]) {
            $previous = [$height, $scene];
            $digest = sourceClip($height, $scene, $frames);
        }
        if ($GLOBALS['stopRequested']) break;
        $case += ['referenceSha256' => $digest];
        $reference = null;
        foreach ($modes as $mode) {
            $target = $rate;
            $samples = [];
            do {
                $caseId = "$key/$mode".($samples ? '/'.count($samples) : '');
                $row = observation($case + compact('mode', 'caseId'), $target, $frames, $profile, $strict, $reference);
                if ($mode === 'software' && $row['mediaAccepted']) $reference = $row;
                $next = null;
                if (isset($row['payloadRateDelta']) && $row['mediaAccepted']) {
                    $samples[] = ['target' => $target, 'payloadBps' => $row['checks']['top']['payloadBps']];
                    if ($adjust) $next = Acceptance::nextTarget($rate, $row['referencePayloadBps'], $samples);
                    $row['search'] = ['attempt' => count($samples), 'limit' => $adjust ? 5 : 1, 'nextTarget' => $next,
                        'final' => $next === null, 'reference' => $key.'/software'];
                }
                yield $row;
                if ($next !== null) {
                    $target = $next;
                    $mode = 'hardware_rate_adjusted';
                }
            } while ($next !== null);
        }
    }
}

function wallLoad(int $seconds, int $frames): int
{
    $began = hrtime(true);
    $end = $began + $seconds * 1000000000;
    $report = new WallReport($seconds, $frames);
    for ($count = 0; $count < $report->limit() && !$GLOBALS['stopRequested'] && !$report->mustStop(); ++$count) {
        $start = hrtime(true);
        if ($start >= $end) break;
        $codec = intdiv($count, 2) % 2 ? 'hevc' : 'h264';
        $ladder = (bool) ($count % 2);
        $row = measure('source.mp4', 720, $codec, 'hardware_required', 2500000, $frames, $ladder, 'shared',
            static fn () => $GLOBALS['stopRequested']);
        $finished = hrtime(true);
        $row = ['type' => 'load', 'iteration' => $count + 1, 'startSeconds' => ($start - $began) / 1e9,
            'elapsedSeconds' => ($finished - $began) / 1e9, 'iterationSeconds' => ($finished - $start) / 1e9,
            'codec' => $codec, 'ladder' => $ladder] + $row;
        $row['status'] = WallReport::passes($row, $frames) ? 'passed' : 'failed';
        $report->add($row);
        emit($row);
    }
    $summary = $report->summary((hrtime(true) - $began) / 1e9, $GLOBALS['stopRequested']);
    emit($summary);
    return $summary['exitCode'];
}

function replay(array $argv): int
{
    $options = getopt('', ['matrix', 'stress:', 'wall-stress:', 'profile:', 'strict-gop', 'diagnose', 'texture', 'repeat:', 'seconds:', 'verify:']);
    if (isset($options['verify'])) {
        try {
            $verified = Acceptance::verify($options['verify']);
            emit($verified);
            return $verified['exitCode'];
        } catch (Throwable $error) {
            emit(['type' => 'summary', 'complete' => false, 'incomplete' => 1, 'reason' => 'invalid_or_incomplete_jsonl', 'exitCode' => 2]);
            return 2;
        }
    }
    $profile = $options['profile'] ?? 'device';
    $matrix = isset($options['matrix']);
    $strict = isset($options['strict-gop']);
    $stress = isset($options['stress']);
    $wall = isset($options['wall-stress']);
    $texture = isset($options['texture']);
    $diagnose = isset($options['diagnose']);
    $repeat = filter_var($options['repeat'] ?? ($texture ? 3 : 1), FILTER_VALIDATE_INT);
    $seconds = filter_var($options['stress'] ?? $options['seconds'] ?? 0, FILTER_VALIDATE_INT);
    $load = filter_var($options['wall-stress'] ?? 0, FILTER_VALIDATE_INT);
    foreach (array_slice($argv, 1) as $arg) {
        if (!preg_match('/^--(?:matrix|strict-gop|diagnose|texture|(?:stress|wall-stress|profile|repeat|seconds)=.+)$/D', $arg)) {
            throw new InvalidArgumentException('Expected a named option or --option=value.');
        }
    }
    if (!in_array($profile, ['device', 'compat', 'paired'], true) || $seconds === false || $load === false || $repeat === false
        || $seconds < 0 || $seconds > 3600 || ($stress && !$seconds) || $repeat < 1 || $repeat > 10
        || ($wall && ($load < 1 || $load > 3600 || $profile === 'compat'))
        || count(array_filter([$matrix, $stress, $wall, $texture, $diagnose])) > 1
        || ($seconds && $wall) || ($stress && isset($options['seconds']))) {
        throw new InvalidArgumentException('invalid_options');
    }
    $frames = $seconds ? 25 * $seconds : 89;
    if ($seconds && $matrix) throw new InvalidArgumentException('Use --seconds only for single-scene trials.');
    if ($wall && ($seconds || $repeat !== 1 || $strict)) throw new InvalidArgumentException('Unsupported wall workload flags.');
    if (PHP_INT_SIZE < 8) throw new RuntimeException('A 64-bit runtime is required.');
    $modes = $texture ? ['software', 'hardware_required'] : ['software', 'hardware_required', 'hardware_preferred', 'ladder', 'software_ladder'];
    if ($diagnose) array_push($modes, 'reverse_ladder', 'separate_ladder', 'isolated_ladder');
    $groups = scenarios($matrix, $repeat, $texture);
    $ids = scenarioIds($groups, $modes);
    $machine = php_uname('m');
    if (PHP_OS_FAMILY === 'Darwin' && preg_match('/Chip:\s*([^\r\n]+)/', command(['system_profiler', 'SPHardwareDataType']), $model)) {
        $machine = trim($model[1]);
    }
    $header = ['type' => 'run', 'schema' => 2, 'depth' => 8, 'matrix' => $matrix,
        'diagnose' => $diagnose, 'texture' => $texture, 'repeat' => $repeat, 'stress' => $stress,
        'manifest' => ['software' => 'libx264/libx265', 'hardware' => 'videotoolbox', 'sharedDecode' => true,
            'lowHeight' => 360, 'lowRate' => 700000, 'color' => 'bt709/tv', 'strictSoftwareFallbackDisabled' => true], 'os' => php_uname('s').' '.php_uname('r'), 'cpu' => $machine, 'php' => PHP_VERSION,
        'ffmpeg' => strtok(command(['ffmpeg', '-version']), "\n"), 'ffprobe' => strtok(command(['ffprobe', '-version']), "\n"),
        'frames' => $frames, 'fps' => 25, 'segmentSeconds' => 3.2, 'threads' => 2,
        'expectedRows' => $wall ? null : count($ids), 'caseIds' => $wall ? [] : $ids,
        'strictGop' => $strict, 'profile' => $wall ? 'wall' : $profile, 'wallTarget' => $load];
    emit($header);
    $directory = sys_get_temp_dir().'/f20-'.bin2hex(random_bytes(12));
    $cwd = getcwd();
    if (!mkdir($directory, 0700) || !chdir($directory)) throw new RuntimeException('workspace_unavailable');
    $GLOBALS['stopRequested'] = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) pcntl_signal($signal, static function () { $GLOBALS['stopRequested'] = true; });
    }
    try {
        if ($wall) {
            sourceClip(720, 'motion', $frames);
            return wallLoad($load, $frames);
        }
        $rows = [];
        foreach (sequence($groups, $modes, $frames, $profile, $strict, !$stress) as $row) {
            $row['type'] = 'observation';
            $row['evidence'] = ['referenceHash' => $row['referenceSha256'], 'codec' => $row['codec'],
                'gop' => 80, 'fps' => 25, 'keyframeRule' => 'expr:gte(n,n_forced*80)',
                'strictHardware' => $row['execution']['actualBackend'] === 'videotoolbox',
                'threads' => 2, 'target' => $row['target'], 'timeBase' => $row['checks']['top']['timeBase'] ?? null];
            emit($row);
            $rows[] = array_intersect_key($row, array_flip(['mode', 'height', 'scene', 'codec', 'repeat', 'status', 'accepted',
                'rateStatus', 'caseId', 'errorCode', 'strictGopMatched'])) + ['execution' => ['fallback' => $row['execution']['fallback']]];
            if ($GLOBALS['stopRequested']) break;
        }
        $summary = Acceptance::summary($rows, $profile, count($ids), !$GLOBALS['stopRequested']);
        emit($summary);
        return $summary['exitCode'];
    } finally {
        if (is_file('source.mp4')) unlink('source.mp4');
        chdir($cwd);
        rmdir($directory);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        exit(replay($argv));
    } catch (Throwable $error) {
        fwrite(STDERR, evidenceError($error).PHP_EOL);
        exit(2);
    }
}
