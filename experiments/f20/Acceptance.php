<?php

declare(strict_types=1);

namespace F20;

require_once __DIR__.'/WallReport.php';
require_once __DIR__.'/Schedule.php';
require_once __DIR__.'/ObservationEvidence.php';

/** The trial result, media verdict, quality measurement and rate pairing have distinct scopes. */
final class Acceptance
{
    public static function classify(array $row, string $profile, bool $strict = false): array
    {
        $run = $row['execution'] ?? [];
        $mode = $row['mode'];
        $hardware = !str_starts_with($mode, 'software');
        $ladder = str_ends_with($mode, 'ladder');
        $failures = $row['issues'] ?? [];
        $delivered = $run['status'] === 'success' && ($row['deliveryVerified'] ?? false);
        $stage = ['encoding' => $run['status'] === 'success' ? 'passed' : 'failed',
            'delivery' => $delivered ? 'passed' : 'skipped', 'media' => 'skipped', 'quality' => 'skipped', 'rate' => 'skipped'];
        $stage['backend'] = 'skipped';
        $status = 'failed';
        $stage['rate'] = isset($row['withinFivePercent']) ? ($row['withinFivePercent'] ? 'passed' : 'rate_unmatched') : 'skipped';
        if (($row['budgetReleased'] ?? false) !== true) $failures[] = 'budget_not_verified';
        if (($row['skipped'] ?? false) === true) {
            $stage['encoding'] = $status = 'skipped';
        } elseif ($run['status'] !== 'success') {
            $code = $run['hardwareFailure']['sessionStatus'] ?? null;
            $codeName = $row['errorCode'] ?? 'execution_failed';
            if (!$failures || $failures === [$codeName]) {
                if (in_array($code, [-12908, -12915], true) && !($run['fallback'] ?? false)
                    && $codeName === 'trial_rejected' && empty($row['receipts'])) {
                    $status = $stage['encoding'] = 'unavailable';
                } elseif ($codeName === 'encoder_missing') {
                    $status = $stage['encoding'] = 'unsupported';
                }
            }
            $failures[] = $row['errorCode'] ?? 'execution_failed';
        } elseif (!$delivered) {
            $stage['delivery'] = 'failed';
            $failures[] = 'delivery_unverified';
        } else {
            $software = !$hardware || ($mode === 'hardware_preferred' && $profile === 'compat'
                && $run['fallback'] && $run['retryCount'] === 1);
            $backend = $software ? 'software' : 'videotoolbox';
            if ($run['actualBackend'] !== $backend || (!$software && $run['trial'] !== 'passed')
                || (!$software && $run['fallback']) || (!$hardware && $run['retryCount'])) $failures[] = 'backend_mismatch';
            $encoder = $software ? ($row['codec'] === 'h264' ? 'libx264' : 'libx265') : $row['codec'].'_videotoolbox';
            if (!in_array($encoder, $run['encoders'], true)) $failures[] = 'encoder_mismatch';
            foreach ($ladder ? ['top', 'low'] : ['top'] as $id) {
                $track = $row['checks'][$id] ?? [];
                if (!self::fragmentVerified($track)) {
                    $failures[] = $id.'.unverified_fragment';
                }
                foreach ($track['reasons'] ?? [] as $reason) $failures[] = $id.'.'.$reason;
                if ($strict && empty($track['strictGopMatched'])) $failures[] = $id.'.strict_gop';
            }
            if (empty($row['renditionAlignmentMatched'])) $failures[] = 'rendition_alignment';
            if (empty($row['aligned'])) $failures[] = 'backend_alignment';
            if (empty($row['avAligned'])) $failures[] = 'audio_alignment';
            $stage['backend'] = array_intersect(['backend_mismatch', 'encoder_mismatch'], $failures) ? 'failed' : 'passed';
            $stage['media'] = array_diff($failures, ['backend_mismatch', 'encoder_mismatch']) ? 'failed' : 'passed';
            if (!$ladder) {
                if (isset($row['qualityRejected'])) {
                    $stage['quality'] = 'failed';
                    $failures[] = 'f17_rejected';
                } elseif (isset($row['qualitySkipped'])) {
                    $stage['quality'] = 'unsupported';
                } elseif (($row['quality']['frames'] ?? 0) !== $row['expectedFrames']
                    || !isset($row['quality']['overall']['ssim']['mean'], $row['quality']['overall']['psnrDb']['mean'])) {
                    $failures[] = 'incomplete_quality';
                    $stage['quality'] = 'failed';
                } else {
                    $stage['quality'] = 'passed';
                }
            }
            if (!$failures) $status = $stage['quality'] === 'unsupported' ? 'unsupported' : 'passed';
        }
        // A valid measurement can remain outside the rate-paired quality population.
        return ['status' => $status, 'stages' => $stage, 'reasons' => array_values(array_unique($failures)),
            'acceptanceStatus' => $status === 'passed' && $stage['rate'] === 'rate_unmatched' ? 'rate_unmatched' : $status,
            'rateStatus' => $stage['rate'], 'mediaAccepted' => $stage['media'] === 'passed',
            'accepted' => $status === 'passed' && $stage['rate'] !== 'rate_unmatched'];
    }

    public static function fragmentVerified(array $track): bool
    {
        return ($track['segmentBoundariesMatched'] ?? null) === true
            && ($track['independentlyDecodable'] ?? null) === true;
    }

    public static function nextTarget(int $base, float $reference, array $samples): ?int
    {
        if (!$samples || count($samples) >= 5 || $reference <= 0 || !is_finite($reference)) return null;
        $floor = 64000;
        $ceiling = min(1000000000, $base * 2);
        $last = end($samples);
        $actual = $last['payloadBps'];
        if ($actual <= 0 || !is_finite($actual) || abs($actual - $reference) * 100 <= 5 * $reference) return null;
        $target = $last['target'];
        $below = $above = null;
        foreach ($samples as $sample) {
            if ($sample['payloadBps'] < $reference) $below = max($below ?? 0, $sample['target']);
            else $above = min($above ?? $ceiling, $sample['target']);
        }
        if (count($samples) === 1) {
            $next = (int) round($target * $reference / $actual);
        } elseif ($below !== null && $above !== null && $below < $above) {
            $next = intdiv($below + $above, 2);
        } else {
            $next = $actual > $reference ? intdiv(min(array_column($samples, 'target')), 2)
                : max(array_column($samples, 'target')) * 2;
        }
        $next = min($ceiling, max($floor, $next));
        return in_array($next, array_column($samples, 'target'), true) ? null : $next;
    }

    public static function qualityLimit(int $frames): ?string
    {
        return $frames > 18000 ? 'f17_frame_limit' : null;
    }

    public static function rates(array $row, ?array $reference): array
    {
        if (!in_array($row['mode'], ['hardware_required', 'hardware_rate_adjusted'], true)
            || !isset($row['checks']['top']['payloadBps'], $reference['checks']['top']['payloadBps'])) return [];
        $bps = $row['checks']['top']['payloadBps'];
        $base = $reference['checks']['top']['payloadBps'];
        if ($base <= 0 || $bps <= 0 || ($reference['bps'] ?? 0) <= 0 || ($row['bps'] ?? 0) <= 0) return [];
        return ['payloadRateDelta' => $bps / $base - 1, 'withinFivePercent' => abs($bps - $base) * 100 <= $base * 5,
            'packagedRateDelta' => $row['bps'] / $reference['bps'] - 1, 'referencePayloadBps' => $base];
    }

    public static function search(array $row, array &$samples, string $base, bool $adjust): array
    {
        if (!in_array($row['mode'], ['hardware_required', 'hardware_rate_adjusted'], true)) return [];
        $usable = isset($row['payloadRateDelta']) && $row['mediaAccepted'] && $row['stages']['backend'] === 'passed';
        if (!$usable && !$samples) return [];
        $attempt = count($samples) + 1;
        $next = null;
        if ($usable) {
            $samples[] = ['target' => $row['target'], 'payloadBps' => $row['checks']['top']['payloadBps']];
            if ($adjust) $next = self::nextTarget($row['rate'], $row['referencePayloadBps'], $samples);
        }
        return ['search' => ['attempt' => $attempt, 'limit' => $adjust ? 5 : 1, 'nextTarget' => $next,
            'final' => $next === null, 'reference' => $base.'/software']];
    }

    public static function pairing(array $row, ?array $reference): array
    {
        if (!isset($row['withinFivePercent'])) return [];
        $a = $row['quality'] ?? [];
        $b = $reference['quality'] ?? [];
        $comparable = isset($a['format'], $a['vmaf'], $a['ffmpeg'], $b['format'], $b['vmaf'], $b['ffmpeg']);
        $same = $comparable && $a['format'] === $b['format'] && $a['vmaf'] === $b['vmaf'] && $a['ffmpeg'] === $b['ffmpeg']
            && isset($row['referenceSha256'], $reference['referenceSha256']) && $reference['referenceSha256'] === $row['referenceSha256'];
        $difference = [];
        foreach (['ssim', 'psnrDb', 'vmaf'] as $metric) {
            $left = $a['overall'][$metric]['mean'] ?? null;
            $right = $b['overall'][$metric]['mean'] ?? null;
            if (is_numeric($left) && is_numeric($right)) $difference[$metric] = $left - $right;
        }
        $paired = $same && $row['withinFivePercent'] && $row['accepted'] && $reference['accepted']
            && ($a['alignment'] ?? null) === 'neighbor_check' && ($b['alignment'] ?? null) === 'neighbor_check'
            && ($a['vmaf']['status'] ?? null) === 'measured' && !empty($a['vmaf']['model'])
            && $a['frames'] === $b['frames'] && ($a['startUs'] ?? null) === ($b['startUs'] ?? null)
            && ($a['durationUs'] ?? null) === ($b['durationUs'] ?? null) && isset($difference['vmaf'])
            && ($row['execution']['actualBackend'] ?? null) === 'videotoolbox';
        $fields = ['pairStatus' => match (true) {
            !$row['withinFivePercent'] => 'rate_unmatched',
            $comparable && !$same => 'model_or_reference_changed',
            !$paired => 'alignment_or_model_unverified',
            default => 'paired',
        }];
        if ($comparable && !$same) $fields['comparisonRejected'] = 'model_or_reference_changed';
        if ($paired) $fields['difference'] = $difference;
        return $fields;
    }

    public static function summary(array $rows, string $profile, int $expected, bool $complete, bool $legacy = false): array
    {
        $counts = ['passed' => 0, 'failed' => 0, 'skipped' => 0, 'unsupported' => 0, 'unavailable' => 0];
        $unmatched = $accepted = $adjustments = $fallbacks = $failures = 0;
        $pairs = $qualityPairs = [];
        $encodingPassed = $mediaPassed = 0;
        foreach ($rows as $row) {
            ++$counts[$row['status']];
            if ($row['accepted']) ++$accepted;
            if ($row['rateStatus'] === 'rate_unmatched') ++$unmatched;
            if ($row['execution']['fallback'] ?? false) ++$fallbacks;
            if ($row['mode'] === 'hardware_rate_adjusted') ++$adjustments;
            if (($row['stages']['encoding'] ?? null) === 'passed') ++$encodingPassed;
            if ($row['mediaAccepted'] ?? false) ++$mediaPassed;
            if (in_array($row['mode'], ['hardware_required', 'hardware_rate_adjusted'], true)) {
                $key = implode('/', [$row['height'], $row['scene'], $row['codec'], $row['repeat'] ?? 1]);
                $rateEligible = $legacy ? $row['accepted'] : (($row['mediaAccepted'] ?? false)
                    && ($row['stages']['backend'] ?? null) === 'passed');
                $pairs[$key] = ($pairs[$key] ?? false) || ($rateEligible && $row['rateStatus'] === 'passed');
                $qualityPairs[$key] = ($qualityPairs[$key] ?? false) || ($row['pairStatus'] ?? null) === 'paired';
            }
            if ($row['status'] === 'passed') continue;
            if ($profile === 'compat' && in_array($row['status'], ['unavailable', 'unsupported'], true)
                && in_array($row['mode'], ['hardware_required', 'ladder'], true)
                && in_array($row['errorCode'] ?? '', ['trial_rejected', 'encoder_missing'], true)) continue;
            ++$failures;
        }
        $incomplete = max(0, $expected + $adjustments - count($rows));
        $complete = $complete && $expected > 0 && !$incomplete && count($rows) === $expected + $adjustments;
        $paired = count(array_filter($pairs));
        $gop = array_values(array_filter($rows, static fn ($row) => isset($row['strictGopMatched'])));
        $strictCount = count(array_filter($gop, static fn ($row) => $row['strictGopMatched']));
        $admitted = 0;
        foreach ($rows as $entry) {
            if ($entry['status'] === 'passed' && ($legacy ? in_array($entry['mode'], ['hardware_required', 'ladder'], true)
                : ($entry['execution']['actualBackend'] ?? null) === 'videotoolbox')) ++$admitted;
        }
        $quality = count(array_filter($qualityPairs));
        $ok = $complete && !$failures && ($profile !== 'paired' || ($legacy ? $paired : $quality) === count($pairs));
        $details = $legacy ? [] : ['encodingPassed' => $encodingPassed, 'mediaPassed' => $mediaPassed,
            'qualityPairs' => $quality, 'rateMatchedQualityUnverified' => $paired - $quality];
        return ['type' => 'summary', 'profile' => $profile, 'total' => count($rows), 'accepted' => $accepted,
            'incomplete' => $incomplete, 'complete' => $complete, 'expected' => $expected,
            'strictGopMatched' => $strictCount, 'gopChecked' => count($gop), 'rateUnmatchedAttempts' => $unmatched,
            'ratePairs' => $paired, 'rateGroups' => count($pairs), 'fallbacks' => $fallbacks,
            'hardwarePassed' => $admitted, 'modePassed' => $ok,
            'acceptanceStatus' => !$complete ? 'incomplete' : (!$ok ? 'failed' : ($unmatched || $counts['unavailable']
                || $counts['unsupported'] || $fallbacks ? 'partial' : 'passed')), 'exitCode' => (int) !$ok] + $counts + $details;
    }

    /** Require a terminating newline, unique work identities, complete groups and a matching summary. */
    public static function verify(string $file): array
    {
        // Malformed nested fields must never become default values through PHP warnings.
        set_error_handler(static function (int $level, string $message): never {
            throw new \UnexpectedValueException('invalid_report_field: '.$message);
        }, E_WARNING | E_NOTICE);
        try {
            return self::replay($file);
        } catch (\TypeError | \ValueError | \ArithmeticError $error) {
            throw new \UnexpectedValueException('invalid_report_value', 0, $error);
        } finally {
            restore_error_handler();
        }
    }

    private static function replay(string $file): array
    {
        $rows = $seen = $pending = [];
        $header = $summary = null;
        $wall = null;
        $legacyWall = null;
        $planned = 0;
        $next = $reference = null;
        $samples = [];
        foreach (self::read($file) as $data) {
            if ($summary !== null) throw new \UnexpectedValueException('incomplete_jsonl');
            if ($header === null) {
                if (($data['type'] ?? '') !== 'run') throw new \UnexpectedValueException('missing_header');
                $header = $data;
                if (!in_array($data['schema'] ?? null, [2, 3], true)) throw new \UnexpectedValueException('invalid_schema');
                ObservationEvidence::header($data);
                if (($data['profile'] ?? null) === 'wall') {
                    if ($data['schema'] !== 2) throw new \UnexpectedValueException('invalid_schema');
                    $wall = WallReport::fromHeader($data);
                    continue;
                }
                foreach (['matrix', 'diagnose', 'texture', 'stress', 'strictGop'] as $flag) {
                    if (!is_bool($data[$flag] ?? null)) throw new \UnexpectedValueException('invalid_header');
                }
                if (!is_int($data['repeat'] ?? null) || $data['repeat'] < 1 || $data['repeat'] > 10
                    || !is_int($data['frames'] ?? null) || $data['frames'] < 1 || $data['frames'] > 90000
                    || count(array_filter([$data['matrix'], $data['diagnose'], $data['texture'], $data['stress']])) > 1) {
                    throw new \UnexpectedValueException('invalid_header');
                }
                $groups = \scenarios($data['matrix'], $data['repeat'], $data['texture']);
                $modes = \scenarioModes($data['texture'], $data['diagnose']);
                $ids = \scenarioIds($groups, $modes);
                if (!in_array($header['profile'] ?? '', ['device', 'compat', 'paired'], true)
                    || ($header['expectedRows'] ?? null) !== count($ids) || ($header['caseIds'] ?? null) !== $ids) {
                    throw new \UnexpectedValueException('invalid_header');
                }
            } elseif (($data['type'] ?? '') === 'summary') {
                $summary = $data;
            } elseif ($wall !== null) {
                $legacy = !array_key_exists('startSeconds', $data);
                $legacyWall ??= $legacy;
                if ($legacy !== $legacyWall) throw new \UnexpectedValueException('inconsistent_wall_timing');
                $wall->add($data);
            } else {
                if (($data['type'] ?? '') !== 'observation') throw new \UnexpectedValueException('invalid_row');
                $id = $data['caseId'] ?? '';
                if (!$id || isset($seen[$id])) throw new \UnexpectedValueException('duplicate_or_missing_case');
                if ($header['schema'] === 2 && (isset($data['checks']['top']['packetTiming']))) {
                    throw new \UnexpectedValueException('inconsistent_schema');
                }
                $base = implode('/', [$data['height'], $data['scene'], $data['codec'], $data['repeat']]);
                if ($header['schema'] === 3) {
                    $case = $groups[$base] ?? [];
                    $adjusted = $next !== null;
                    $expected = $adjusted ? $base.'/hardware_rate_adjusted/'.count($samples) : ($ids[$planned] ?? null);
                    foreach ($case as $field => $value) {
                        if (($data[$field] ?? null) !== $value) throw new \UnexpectedValueException('invalid_scenario');
                    }
                    if (!$case || $id !== $expected || $id !== $base.'/'.$data['mode'].($adjusted ? '/'.count($samples) : '')
                        || $data['rate'] !== $case['rate'] || $data['target'] !== ($next ?? $case['rate'])
                        || ($adjusted && ($data['mode'] !== 'hardware_rate_adjusted' || $base !== $previousBase))) {
                        throw new \UnexpectedValueException('search_or_case_order');
                    }
                    if (!$adjusted) {
                        ++$planned;
                        $samples = [];
                    }
                    if ($data['mode'] === 'software') $reference = null;
                    ObservationEvidence::verify($data, $reference, $header['frames']);
                    $search = self::search($data, $samples, $base, !$header['stress']);
                    ObservationEvidence::fields($data, $search, ['search']);
                    $next = $search['search']['nextTarget'] ?? null;
                    $previousBase = $base;
                    $pair = self::pairing($data, $reference);
                    ObservationEvidence::fields($data, $pair, ['pairStatus', 'comparisonRejected', 'difference']);
                    if (isset($data['quality']) && ($data['quality']['eligiblePair'] ?? null) !== (($pair['pairStatus'] ?? null) === 'paired')) {
                        throw new \UnexpectedValueException('quality_pair_mismatch');
                    }
                    if ($data['mode'] === 'software' && $data['mediaAccepted']) $reference = $data;
                } elseif ($data['mode'] === 'hardware_rate_adjusted') {
                    $i = $data['search']['attempt'] ?? 0;
                    $previous = $base.'/'.($i === 2 ? 'hardware_required' : 'hardware_rate_adjusted/'.($i - 2));
                    if (!is_int($i) || $i < 2 || $i > 5 || $id !== $base.'/hardware_rate_adjusted/'.($i - 1)
                        || ($seen[$previous] ?? null) !== $data['target']) throw new \UnexpectedValueException('search_chain');
                } elseif ($id !== $base.'/'.$data['mode'] || !in_array($id, $header['caseIds'], true)) {
                    throw new \UnexpectedValueException('unexpected_case');
                }
                $seen[$id] = $data['search']['nextTarget'] ?? 0;
                if (!empty($seen[$id])) {
                    $pending[$id] = true;
                }
                if (isset($previous)) unset($pending[$previous], $previous);
                $verdict = self::classify($data, $header['profile'], $header['strictGop']);
                foreach ($verdict as $name => $value) {
                    if (($data[$name] ?? null) !== $value) throw new \UnexpectedValueException('verdict_mismatch');
                }
                $rows[] = self::summaryRow($data);
            }
        }
        if ($wall !== null && $summary !== null) return $wall->verify($summary, $legacyWall ?? false);
        $legacy = ($header['schema'] ?? null) === 2;
        $complete = $legacy ? !$pending && $header && !array_diff($header['caseIds'], array_keys($seen))
            : $header && $planned === $header['expectedRows'] && $next === null;
        if (!$summary || !$complete || $summary !== self::summary($rows, $header['profile'], $header['expectedRows'], true, $legacy)) {
            throw new \UnexpectedValueException('incomplete_run');
        }
        return $summary;
    }

    public static function summaryRow(array $row): array
    {
        return array_intersect_key($row, array_flip(['mode', 'height', 'scene', 'codec', 'repeat', 'status', 'accepted',
            'rateStatus', 'caseId', 'errorCode', 'strictGopMatched', 'pairStatus', 'mediaAccepted', 'stages']))
            + ['execution' => array_intersect_key($row['execution'], array_flip(['fallback', 'actualBackend']))];
    }

    private static function read(string $file): \Generator
    {
        if (!is_file($file) || !is_readable($file)) throw new \UnexpectedValueException('missing_run');
        $stream = fopen($file, 'rb');
        if ($stream === false) throw new \UnexpectedValueException('missing_run');
        try {
            while (($line = fgets($stream)) !== false) {
                if (!str_ends_with($line, "\n")) throw new \UnexpectedValueException('incomplete_jsonl');
                $data = json_decode($line, true, 100, JSON_THROW_ON_ERROR);
                if (!is_array($data)) throw new \UnexpectedValueException('invalid_row');
                yield $data;
            }
            if (!feof($stream)) throw new \UnexpectedValueException('incomplete_jsonl');
        } finally {
            fclose($stream);
        }
    }
}
