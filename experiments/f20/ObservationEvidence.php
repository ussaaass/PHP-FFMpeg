<?php

declare(strict_types=1);

namespace F20;

require_once __DIR__.'/SegmentAudit.php';

/** Cross-check saved observations; only the live audit can verify media bytes. */
final class ObservationEvidence
{
    public static function verify(array $row, ?array $reference, int $frames): void
    {
        [$policy, $ladder, $layout] = \workload($row['mode']);
        $run = $row['execution'];
        $attempts = $run['attempts'];
        $last = $attempts[array_key_last($attempts)] ?? [];
        $first = $attempts[0]['report'] ?? [];
        $final = $last['report'] ?? [];
        $settings = $final['settings'] ?? [];
        $hash = $row['referenceSha256'] ?? '';
        $hardware = $run['actualBackend'] === 'videotoolbox';
        self::check($row['policy'] === $policy && $row['layout'] === $layout && $row['expectedFrames'] === $frames
            && preg_match('/^[a-f0-9]{64}$/D', $hash) && (!isset($reference) || $reference['referenceSha256'] === $hash)
            && $row['evidence'] === ['referenceHash' => $hash, 'codec' => $row['codec'], 'gop' => 80, 'fps' => 25,
                'keyframeRule' => 'expr:gte(n,n_forced*80)', 'strictHardware' => $hardware, 'threads' => 2,
                'target' => $row['target'], 'timeBase' => $row['checks']['top']['timeBase'] ?? null]);
        $requested = $policy === 'software' ? 'software' : 'videotoolbox';
        $fallback = count($attempts) === 2;
        $trial = match (true) {
            !$attempts || ($attempts[0]['backend'] ?? null) === 'software' => 'unattempted',
            isset($run['hardwareFailure']) => 'failed',
            isset($first['elapsedMs']['restore']) || isset($first['elapsedMs']['encode'])
                || ($first['failure']['stage'] ?? null) === 'restore' => 'passed',
            default => 'unknown',
        };
        self::check(count($attempts) <= 2 && $run['policy'] === $policy && $run['requestedBackend'] === $requested
            && (!$attempts || ($attempts[0]['backend'] ?? null) === $requested)
            && $run['status'] === ($final['status'] ?? 'failed') && $run['trial'] === $trial
            && $run['actualBackend'] === (!empty($run['admissionPending']) ? null : ($settings['backend'] ?? null))
            && $run['fallback'] === $fallback && $run['retryCount'] === (int) $fallback
            && $run['encodeMs'] === ($final['elapsedMs']['encode'] ?? null)
            && $run['encoders'] === array_column($settings['tracks'] ?? [], 'encoder')
            && (!$fallback || ($policy === 'hardware_preferred' && ($last['backend'] ?? null) === 'software'
                && $trial === 'failed' && in_array($run['hardwareFailure']['sessionStatus'] ?? null, [-12908, -12915], true)
                && empty($first['artifacts']['receipts'])))
            && $row['budgetReleased'] === ($row['remainingJobs'] === 1 && $row['remainingHardwareSlots'] === 3));
        foreach ($attempts as $attempt) {
            $source = $attempt['report']['sourceSha256'] ?? null;
            self::check($source === null || $source === $hash);
        }

        $expectedIds = $ladder ? ($layout === 'reversed' ? ['low', 'top'] : ['top', 'low']) : ['top'];
        $timeline = $row['timeline'] ?? [];
        $checks = $row['checks'] ?? [];
        $hasMedia = $run['status'] === 'success' && ($row['deliveryVerified'] ?? false);
        if ($hasMedia) {
            $artifacts = $final['artifacts'] ?? [];
            self::check(($final['sourceSha256'] ?? null) === $hash && count($artifacts['receipts'] ?? []) === $row['receipts']
                && array_keys($timeline) === [...$expectedIds, 'en'] && array_keys($checks) === $expectedIds);
            self::verifyRate($row['bps'], $row['bytes'], $frames);
            self::check(preg_match('/^[a-f0-9]{64}$/D', $row['packagedSha256']) === 1);
        }
        $cuts = [];
        $gops = [];
        foreach ($checks as $id => $track) {
            if (isset($track['payloadBps'])) self::verifyRate($track['payloadBps'], $track['payloadBytes'], $frames);
            if (isset($track['exception'])) {
                self::check(empty($track['segmentBoundariesMatched']) && empty($track['independentlyDecodable']));
                continue;
            }
            self::check(in_array($id, $expectedIds, true) && isset($track['packetTiming'], $timeline[$id]));
            $calculated = SegmentAudit::evaluate($frames, $track['actualKeyframes'], $track['segmentFrames'],
                $track['packetTiming'], $track['boundaryIdr'], $track['decodedFrames'], $hardware);
            if ($track['idrFrames'] !== $track['actualKeyframes']) $calculated['reasons'][] = 'sync_sample_mismatch';
            foreach ($calculated as $field => $value) self::check(($track[$field] ?? null) === $value);
            [$scale, $durations] = $timeline[$id];
            self::check(is_int($scale) && $scale > 0 && $scale % 25 === 0 && $track['timeBase'] === '1/'.$scale
                && abs((float) $track['seconds'] - $frames / 25) <= 1e-6
                && $track['firstDts'] === $track['packetTiming'][0][1] * intdiv($scale, 25)
                && $track['lastDts'] === $track['packetTiming'][array_key_last($track['packetTiming'])][1] * intdiv($scale, 25)
                && $durations === array_map(static fn (int $n): int => $n * intdiv($scale, 25), $track['segmentFrames']));
            $cuts[$id] = $track['segmentFrames'];
            $gops[$id] = $track['strictGopMatched'];
        }
        if ($timeline) {
            [$scale, $durations] = $timeline['en'];
            $cursor = 0;
            $audioMatched = true;
            foreach ($durations as $i => $duration) {
                self::check(is_int($duration) && $duration > 0);
                $cursor += $duration;
                if (abs(25 * $cursor - min($frames, 80 * ($i + 1)) * $scale) > 1024 * 25) $audioMatched = false;
            }
            $audioMatched = $audioMatched && $cursor * 25 === $frames * $scale && count($durations) === intdiv($frames + 79, 80)
                && !in_array('en.manifest_gap', $row['issues'], true);
            self::check($scale === 48000 && $row['avAligned'] === $audioMatched
                && $row['audio'] === ['segments' => count($durations), 'ticks' => $cursor, 'timescale' => $scale]
                && $row['renditionAlignmentMatched'] === (isset($cuts['top']) && count($cuts) === count($expectedIds)
                    && (!$ladder || $cuts['top'] === $cuts['low'])));
        }
        $aligned = $row['mode'] === 'software' || (isset($reference['timeline'], $timeline['top'], $timeline['en'])
            && $reference['timeline']['top'] === $timeline['top'] && $reference['timeline']['en'] === $timeline['en']);
        self::check($row['aligned'] === $aligned && ($row['strictGopMatched'] ?? null) === (isset($gops['top'])
            ? count($gops) === count($checks) && !in_array(false, $gops, true) : null));
        $rates = Acceptance::rates($row, $reference);
        self::fields($row, $rates, ['payloadRateDelta', 'withinFivePercent', 'packagedRateDelta', 'referencePayloadBps']);
        if (isset($row['quality'])) self::verifyQuality($row['quality'], $frames);
    }

    public static function fields(array $row, array $expected, array $fields): void
    {
        foreach ($fields as $field) {
            self::check(array_key_exists($field, $row) === array_key_exists($field, $expected)
                && (!array_key_exists($field, $expected) || self::same($row[$field], $expected[$field])));
        }
    }

    private static function same(mixed $actual, mixed $expected): bool
    {
        if (is_array($expected)) {
            if (!is_array($actual) || array_keys($actual) !== array_keys($expected)) return false;
            foreach ($expected as $key => $value) if (!self::same($actual[$key], $value)) return false;
            return true;
        }
        if (is_float($expected) && (is_int($actual) || is_float($actual))) return abs($expected - $actual) <= 1e-12;
        return $expected === $actual;
    }

    private static function verifyRate(mixed $bps, mixed $bytes, int $frames): void
    {
        self::check(is_int($bytes) && $bytes > 0 && (is_int($bps) || is_float($bps))
            && abs($bps - $bytes * 8 * 25 / $frames) <= 1e-6);
    }

    private static function verifyQuality(array $q, int $frames): void
    {
        self::check(($q['frames'] ?? null) === $frames && ($q['durationUs'] ?? null) === $frames * 40000
            && ($q['startUs'] ?? null) === 0 && ($q['segmentMs'] ?? null) === 3200
            && in_array($q['alignment'] ?? null, ['inconclusive', 'neighbor_check'], true)
            && ($q['scaling'] ?? null) === 'none' && in_array($q['vmaf']['status'] ?? null, ['measured', 'skipped'], true));
        $ssim = $q['overall']['ssim']['mean'] ?? null;
        $psnr = $q['overall']['psnrDb']['mean'] ?? null;
        $vmaf = $q['overall']['vmaf']['mean'] ?? null;
        self::check(is_numeric($ssim) && $ssim >= -1 && $ssim <= 1 && ($psnr === 'inf' || is_numeric($psnr))
            && ($q['vmaf']['status'] === 'measured' ? is_numeric($vmaf) && $vmaf >= 0 && $vmaf <= 100 : $vmaf === null));
    }

    private static function check(bool $condition): void
    {
        if (!$condition) throw new \UnexpectedValueException('observation_evidence_mismatch');
    }
}
