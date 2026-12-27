<?php

declare(strict_types=1);

use F20\SegmentAudit;

require_once __DIR__.'/SegmentAudit.php';
require_once dirname(__DIR__, 2).'/vendor/autoload.php';

// Read-only intake of the original F20 schedule. A close check is mandatory before opening a host load file.
function frozen(string $path): array
{
    if (!is_file($path)) throw new UnexpectedValueException('missing_evidence');
    if (PHP_OS_FAMILY === 'Darwin') {
        $open = new Symfony\Component\Process\Process(['lsof', '-Fa', $path]);
        if ($open->run() !== 1 || trim($open->getErrorOutput()) || preg_match('/^a[wu]/m', $open->getOutput())) {
            throw new UnexpectedValueException('writer_or_unknown_state');
        }
    }
    $before = hash_file('sha256', $path);
    $rows = [];
    foreach (new SplFileObject($path, 'rb') as $line) {
        if ($line === false || $line === '') continue;
        if (!str_ends_with($line, "\n")) throw new UnexpectedValueException('unterminated_record');
        $row = json_decode($line, true, 100, JSON_THROW_ON_ERROR);
        if (!is_array($row)) throw new UnexpectedValueException('invalid_record');
        $rows[] = $row;
    }
    if (!$rows || $before !== hash_file('sha256', $path)) throw new UnexpectedValueException('unstable_evidence');
    return [$rows, $before];
}

function legacyPayload(array $row, int $frames, bool $hardware): float
{
    $check = $row['checks']['top'] ?? [];
    $bytes = $check['payloadBytes'] ?? null;
    $bps = $check['payloadBps'] ?? null;
    $keys = range(0, $frames - 1, 80);
    $lengths = array_map(static fn (int $start): int => min(80, $frames - $start) * 512, $keys);
    $dts = $check['firstDts'] ?? null;
    if (($check['frames'] ?? null) !== $frames || ($check['gop'] ?? null) !== 80
        || ($check['keyframes'] ?? null) !== $keys || ($check['timeBase'] ?? null) !== '1/12800'
        || !is_int($dts) || $dts > 0 || ($hardware && $dts !== 0)
        || ($check['lastDts'] ?? null) !== $dts + ($frames - 1) * 512
        || ($row['timeline']['top'] ?? null) !== [12800, $lengths]
        || !is_int($bytes) || $bytes <= 0 || !is_numeric($bps) || abs($bps - $bytes * 200 / $frames) > 1e-6) {
        throw new UnexpectedValueException('unverified_legacy_video');
    }
    $audio = $row['timeline']['en'] ?? [];
    $ticks = $audio[1] ?? null;
    if (($audio[0] ?? null) !== 48000 || !is_array($ticks) || array_values($ticks) !== $ticks || count($ticks) !== count($keys)) {
        throw new UnexpectedValueException('unverified_legacy_audio');
    }
    $end = 0;
    foreach ($ticks as $i => $duration) {
        if (!is_int($duration) || $duration <= 0) throw new UnexpectedValueException('unverified_legacy_audio');
        $end += $duration;
        if (abs($end - min($frames, 80 * ($i + 1)) * 1920) > 1024) throw new UnexpectedValueException('unverified_legacy_audio');
    }
    if ($end !== $frames * 1920) throw new UnexpectedValueException('unverified_legacy_audio');
    return (float) $bps;
}

function legacy(string $file, bool $load): array
{
    [$rows, $hash] = frozen($file);
    $run = array_shift($rows);
    $frames = $load ? 15000 : 89;
    if (($run['frames'] ?? null) !== $frames || ($run['fps'] ?? null) !== 25 || ($run['segmentSeconds'] ?? null) !== 3.2) {
        throw new UnexpectedValueException('wrong_run');
    }
    $groups = $order = [];
    $types = ['software', 'hardware_required', 'hardware_preferred', 'ladder', 'software_ladder'];
    if (!$load) $types[] = 'hardware_rate_adjusted';
    foreach ($rows as $r) {
        if (!is_int($r['height'] ?? null) || !is_string($r['scene'] ?? null) || !is_string($r['codec'] ?? null)
            || !is_string($r['mode'] ?? null)) throw new UnexpectedValueException('invalid_case');
        $id = $r['height'].'/'.$r['scene'].'/'.$r['codec'];
        $mode = $r['mode'];
        if (!in_array($mode, $types, true) || isset($groups[$id][$mode])) throw new UnexpectedValueException('duplicate_case');
        $groups[$id][$mode] = $r;
        $order[] = "$id/$mode";
    }
    $counts = $pairs = $attempts = $quality = $schedule = [];
    foreach ($load ? [720] : [720, 1080, 2160] as $height) {
        foreach ($load ? ['motion'] : ['static', 'motion', 'texture'] as $scene) {
            foreach (['h264', 'hevc'] as $codec) {
                $id = "$height/$scene/$codec";
                $group = $groups[$id] ?? [];
                if (array_diff(array_slice($types, 0, 5), array_keys($group))) throw new UnexpectedValueException('incomplete_group');
                $baseline = $group['software'];
                $reference = legacyPayload($baseline, $frames, false);
                $baseRate = [720 => 2500000, 1080 => 5000000, 2160 => 16000000][$height];
                $pairs[$id] = false;
                $first = null;
                foreach ($group as $mode => $r) {
                    $e = $r['execution'] ?? [];
                    $hw = !str_starts_with($mode, 'software');
                    $encoder = $hw ? $codec.'_videotoolbox' : ($codec === 'h264' ? 'libx264' : 'libx265');
                    $ok = ($e['status'] ?? null) === 'success' && ($e['actualBackend'] ?? null) === ($hw ? 'videotoolbox' : 'software')
                        && ($e['fallback'] ?? null) === false && ($e['retryCount'] ?? null) === 0 && (!$hw || ($e['trial'] ?? null) === 'passed')
                        && in_array($encoder, $e['encoders'] ?? [], true);
                    $target = $baseRate;
                    if ($mode === 'hardware_rate_adjusted') {
                        if ($first === null || $first['withinFivePercent']) throw new UnexpectedValueException('adjustment_schedule');
                        $target = (int) max(64000, min($baseRate * 2, round($baseRate / (1 + $first['delta']))));
                    }
                    if (($r['rate'] ?? null) !== $baseRate || ($r['target'] ?? null) !== $target) throw new UnexpectedValueException('wrong_target');
                    $recordedAlignment = $r['aligned'] ?? null;
                    $timeline = $r['timeline'] ?? [];
                    $aligned = isset($timeline['top'], $timeline['en']) && $timeline['top'] === ($baseline['timeline']['top'] ?? null)
                        && $timeline['en'] === ($baseline['timeline']['en'] ?? null);
                    $eligible = $ok && !isset($r['rejected']) && !isset($r['qualityRejected']);
                    $derived = !$load && $mode === 'hardware_required' && !array_key_exists('aligned', $r);
                    $original = $eligible && $recordedAlignment === true;
                    $accepted = $eligible && $aligned && ($original || $derived);
                    if (($eligible && !$accepted) || ($original && !$aligned)) throw new UnexpectedValueException('unverified_legacy_alignment');
                    $counts[$mode] ??= ['executed' => 0, 'originalAccepted' => 0, 'recheckedAccepted' => 0, 'total' => 0];
                    ++$counts[$mode]['total'];
                    $counts[$mode]['executed'] += (int) $ok;
                    $counts[$mode]['originalAccepted'] += (int) $original;
                    $counts[$mode]['recheckedAccepted'] += (int) $accepted;
                    $delta = null;
                    if ($accepted && !str_ends_with($mode, 'ladder')) {
                        $q = $r['quality'] ?? [];
                        if (($q['frames'] ?? null) !== $frames || ($q['durationUs'] ?? null) !== $frames * 40000
                            || ($q['startUs'] ?? null) !== 0 || !isset($q['format'], $q['vmaf'], $q['ffmpeg'], $q['alignment'], $q['overall'])
                            || $q['format'] !== ($baseline['quality']['format'] ?? null)
                            || $q['vmaf'] !== ($baseline['quality']['vmaf'] ?? null) || $q['ffmpeg'] !== ($baseline['quality']['ffmpeg'] ?? null)) {
                            throw new UnexpectedValueException('quality_incomplete_or_changed');
                        }
                        $bps = legacyPayload($r, $frames, $hw);
                        $delta = $bps / $reference - 1;
                        $matched = abs($bps - $reference) * 100 <= $reference * 5;
                        if (in_array($mode, ['hardware_required', 'hardware_rate_adjusted'], true)) {
                            if ($matched !== ($r['withinFivePercent'] ?? null) || !is_numeric($r['payloadRateDelta'] ?? null)
                                || abs($delta - $r['payloadRateDelta']) > 1e-12 || ($derived && $matched)) {
                                throw new UnexpectedValueException('rate_flag');
                            }
                            $pairs[$id] = $pairs[$id] || $matched;
                            $attempt = ['mode' => $mode, 'target' => $target, 'delta' => $delta, 'payloadBps' => $bps,
                                'withinFivePercent' => $matched, 'recordedAligned' => $recordedAlignment, 'timelineMatched' => $aligned,
                                'alignmentEvidence' => $derived ? 'derived_from_saved_timeline_and_checks' : 'recorded_and_checked',
                                'pairStatus' => $matched ? 'unverified_reference_hash' : 'rate_unmatched'];
                            $attempts[$id][] = $attempt;
                            if ($mode === 'hardware_required') $first = $attempt;
                        }
                        $quality[$id][$mode] = array_intersect_key($q, array_flip(['format', 'vmaf', 'alignment', 'overall', 'segmentP05']))
                            + ['payloadBps' => $bps, 'bps' => $r['bps'] ?? null, 'bytes' => $r['bytes'] ?? null, 'referenceHashRecorded' => false];
                    }
                    if ($load) {
                        $loadRows[] = ['id' => $id, 'mode' => $mode, 'execution' => $e['status'], 'acceptedOriginally' => $accepted,
                            'backend' => $e['actualBackend'], 'fallback' => $e['fallback'], 'wallSeconds' => $r['wallSeconds'] ?? null,
                            'encodeMs' => $e['encodeMs'], 'fps' => $r['fps'] ?? null, 'speed' => $r['speed'] ?? null,
                            'segments' => array_map(static fn ($t) => count($t[1]), $r['timeline'] ?? []),
                            'keys' => $r['checks']['top']['keyframes'] ?? [], 'qualityFrames' => $r['quality']['frames'] ?? null,
                            'videoAligned' => ($timeline['top'] ?? null) === $baseline['timeline']['top'],
                            'audioAligned' => ($timeline['en'] ?? null) === $baseline['timeline']['en'],
                            'budgetReleased' => 'unrecorded'];
                    }
                }
                $adjusted = !$load && $first !== null && !$first['withinFivePercent'];
                if ($first === null || !isset($attempts[$id]) || count($attempts[$id]) !== (1 + (int) $adjusted)
                    || $adjusted !== isset($group['hardware_rate_adjusted'])
                    || ($first['recordedAligned'] === null) !== $adjusted) {
                    throw new UnexpectedValueException('adjustment_schedule');
                }
                $modes = array_slice($types, 0, 5);
                if ($adjusted) array_splice($modes, 2, 0, ['hardware_rate_adjusted']);
                foreach ($modes as $mode) $schedule[] = "$id/$mode";
                unset($groups[$id]);
            }
        }
    }
    if ($groups || $order !== $schedule || count($rows) !== ($load ? 10 : 99)) throw new UnexpectedValueException('incomplete_matrix');
    return ['legacy' => true, 'sha256' => $hash, 'complete' => true, 'environment' => $run, 'rows' => count($rows),
        'modes' => $counts, 'ratePairs' => count(array_filter($pairs)), 'rateGroups' => count($pairs),
        'attempts' => $attempts, 'quality' => $quality, 'load' => $loadRows ?? []];
}

function ladder(string $folder): array
{
    [$trials, $sha] = frozen($folder.'/ladder.jsonl');
    $seen = [];
    $replayed = [];
    foreach ($trials as $trial) {
        $key = implode('/', [$trial['h'], $trial['scene'], $trial['codec']]);
        if (isset($seen[$key])) throw new UnexpectedValueException('duplicate_group');
        foreach (['top', 'low'] as $id) {
            $track = $trial[$id];
            $keys = $track['keys'];
            if ($track['count'] !== 89 || $track['timescale'] !== 12800 || $track['ticks'] !== [40960, 4608]
                || $track['parts'] !== ['0.m4s', '1.m4s'] || array_diff([0, 80], $keys)) {
                throw new UnexpectedValueException('unverified_cut');
            }
            $seen[$key][$id] = ['keyframes' => $keys, 'extra' => array_values(array_diff($keys, [0, 80])),
                'strict' => $keys === [0, 80], 'lengths' => [80, 9], 'packetTiming' => 'checked_by_ladder_script'];
        }
    }
    foreach ([720, 1080, 2160] as $height) foreach (['static', 'motion', 'texture'] as $scene) {
        foreach (['h264', 'hevc'] as $codec) if (!isset($seen["$height/$scene/$codec"])) throw new UnexpectedValueException('missing_ladder');
    }
    if (count($seen) !== 18) throw new UnexpectedValueException('unexpected_ladder');
    foreach (['h264', 'hevc', 'probe'] as $codec) foreach (['top', 'low'] as $track) {
        $path = $folder.'/'.$codec.'-'.$track.'.mp4';
        if (is_file($path)) $replayed[basename($path)] = ['sha256' => hash_file('sha256', $path)] + SegmentAudit::replay($path, 89);
    }
    return ['sha256' => $sha, 'legacy' => true, 'groups' => $seen, 'retainedFiles' => $replayed];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

try {
    $folder = $argv[1] ?? '';
    if (!is_dir($folder) || !in_array($argv[2] ?? '', ['matrix', 'load', 'ladder'], true)) throw new InvalidArgumentException('invalid_source');
    $result = match ($argv[2]) {
        'ladder' => ladder($folder),
        'load' => legacy($folder.'/f20-load.jsonl', true),
        'matrix' => legacy($folder.'/f20-matrix.jsonl', false),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    echo json_encode(['legacy' => true, 'complete' => false, 'reason' => 'unverified_or_incomplete']), PHP_EOL;
    exit(2);
}
