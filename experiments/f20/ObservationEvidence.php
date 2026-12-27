<?php

declare(strict_types=1);

namespace F20;

require_once __DIR__.'/SegmentAudit.php';

/** Cross-check saved observations; only the live audit can verify media bytes. */
final class ObservationEvidence
{
    public static function header(array $header): void
    {
        $manifest = ['software' => 'libx264/libx265', 'hardware' => 'videotoolbox', 'sharedDecode' => true,
            'lowHeight' => 360, 'lowRate' => 700000, 'color' => 'bt709/tv', 'strictSoftwareFallbackDisabled' => true];
        self::check(($header['fps'] ?? null) === 25 && ($header['threads'] ?? null) === 2
            && ($header['depth'] ?? null) === 8 && ($header['segmentSeconds'] ?? null) === 3.2
            && is_array($header['manifest'] ?? null) && self::objectMatches($header['manifest'], $manifest));
        foreach (['os', 'cpu', 'php', 'ffmpeg', 'ffprobe'] as $key) {
            self::check(is_string($header[$key] ?? null) && trim($header[$key]) !== '');
        }
        if (($header['profile'] ?? null) === 'wall') return;
        $frames = $header['frames'] ?? null;
        self::check(is_int($frames) && ($frames === 89 || ($frames > 0 && $frames % 25 === 0))
            && (empty($header['matrix']) || $frames === 89) && (empty($header['stress']) || $frames !== 89)
            && !array_key_exists('wallAudit', $header) && ($header['wallTarget'] ?? null) === 0);
    }

    private static function objectMatches(array $actual, array $expected): bool
    {
        ksort($actual);
        ksort($expected);
        return $actual === $expected;
    }

    private static function positive(mixed $value): bool
    {
        return (is_float($value) || is_int($value)) && is_finite($value) && $value > 0;
    }

    private static function isList(array $values): bool
    {
        $index = 0;
        foreach ($values as $key => $value) {
            if ($key !== $index++) return false;
        }
        return true;
    }

    /** Both workloads use measure(). A failed trial may have no settings or encoding timer. */
    public static function execution(array $row, int $frames, int $height, int $target, bool $ladder,
        string $layout, ?float $iteration = null): void
    {
        $run = $row['execution'];
        $attempts = $run['attempts'];
        self::check(self::isList($attempts) && $row['expectedFrames'] === $frames && $row['layout'] === $layout
            && self::same($row['inputSeconds'], $frames / 25) && self::positive($row['wallSeconds'])
            && self::positive($row['auditWallSeconds']) && ($iteration === null || max($row['auditWallSeconds'], $row['wallSeconds']) <= $iteration + 1e-9));
        $success = $run['status'] === 'success';
        $last = $attempts[array_key_last($attempts)] ?? [];
        $report = $last['report'] ?? [];
        if ($report instanceof \JsonSerializable) $report = $report->jsonSerialize();
        $ms = $run['encodeMs'];
        self::check($ms === ($report['elapsedMs']['encode'] ?? null));
        if ($success) {
            self::check($report['status'] === 'success' && is_bool($row['deliveryVerified'])
                && empty($run['admissionPending']) && empty($row['skipped']));
        }
        if ($success && (isset($row['fps']) || isset($row['speed']) || $row['deliveryVerified'] || !isset($row['rejected']))) {
            self::check(self::positive($ms) && $ms / 1000 <= $row['wallSeconds'] + 1e-6
                && $row['wallSeconds'] <= $row['auditWallSeconds'] && self::positive($row['fps']) && self::positive($row['speed']));
            $seconds = $ms / 1000;
            self::check(self::same($row['fps'], $frames / $seconds) && self::same($row['speed'], $frames / 25 / $seconds));
        } else {
            // On exceptions the two clocks are read in reverse order in finally.
            self::check(!array_key_exists('fps', $row) && !array_key_exists('speed', $row)
                && ($ms === null || (self::positive($ms) && $ms / 1000 <= $row['wallSeconds'] + 1e-6))
                && $row['wallSeconds'] >= $row['auditWallSeconds']);
        }
        if (!$success) {
            self::check($run['status'] === 'failed' && empty($row['deliveryVerified']) && !isset($row['quality']));
            return;
        }
        if (count($attempts) === 2) {
            self::check($iteration === null && $run['policy'] === 'hardware_preferred'
                && $run['hardwareFailure']['reason'] === 'hardware_trial_failed');
        } else {
            self::check(!isset($run['hardwareFailure']));
        }
        $backend = $run['actualBackend'];
        $settings = $report['settings'];
        $codec = $row['codec'];
        $software = $backend === 'software';
        self::check(in_array($codec, ['h264', 'hevc'], true) && $last['backend'] === $backend
            && $settings['backend'] === $backend && $backend === (count($attempts) === 2 ? 'software' : $run['requestedBackend'])
            && $settings['threads'] === 2 && $settings['sharedDecode'] === ($layout !== 'separate')
            && $settings['processes'] === match ($layout) { 'separate' => 3, 'isolated' => 2, default => 1 }
            && $settings['fragmentMicros'] === 3200000 && self::objectMatches($settings['plan'], ['videoStream' => null, 'fps' => null,
                'micros' => 3200000, 'layout' => 'separate', 'limit' => null, 'join' => true]));
        $encoder = $software ? ($codec === 'h264' ? 'libx264' : 'libx265') : $codec.'_videotoolbox';
        $ids = $ladder ? ($layout === 'reversed' ? ['low', 'top'] : ['top', 'low']) : ['top'];
        $tracks = $settings['tracks'];
        self::check(self::isList($tracks) && count($tracks) === count($ids) + 1);
        foreach ([...$ids, 'en'] as $i => $id) {
            $track = $tracks[$i];
            $audio = $id === 'en';
            $h = $id === 'low' ? 360 : $height;
            $request = $audio ? ['stream' => 1, 'default' => true, 'sampleRate' => 48000, 'channels' => 1, 'bitrate' => 128000]
                : ['codec' => $codec, 'height' => $h, 'bitrate' => $id === 'low' ? 700000 : $target];
            self::check(self::objectMatches($track['requested'], $request) && $track['encoder'] === ($audio ? 'aac' : $encoder)
                && $track['resolution'] === ($audio ? null : intdiv($h * 16, 9).'x'.$h)
                && $track['threads'] === ($audio || !$software ? 1 : 2)
                && $track['isolated'] === ($layout === 'isolated' && $id === 'top')
                && $track['timescale'] === ($row['timeline'][$id][0] ?? ($audio ? 48000 : 12800)));
        }
    }

    public static function verify(array $row, ?array $reference, int $frames): void
    {
        [$policy, $ladder, $layout] = \workload($row['mode']);
        self::execution($row, $frames, $row['height'], $row['target'], $ladder, $layout);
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
                && $trial === 'failed' && $first['status'] === 'failed' && $first['failure']['stage'] === 'preflight'
                && !isset($first['elapsedMs']['encode']) && in_array($run['hardwareFailure']['sessionStatus'] ?? null, [-12908, -12915], true)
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
            self::check(is_bool($row['avAligned']) && is_bool($row['renditionAlignmentMatched']));
            $artifacts = $final['artifacts'] ?? [];
            self::check(($final['sourceSha256'] ?? null) === $hash && count($artifacts['receipts'] ?? []) === $row['receipts']
                && array_keys($timeline) === [...$expectedIds, 'en'] && array_keys($checks) === $expectedIds);
            self::verifyRate($row['bps'], $row['bytes'], $frames);
            self::check(preg_match('/^[a-f0-9]{64}$/D', $row['packagedSha256']) === 1);
        }
        $cuts = [];
        $gops = [];
        foreach ($checks as $id => $track) {
            if (!isset($track['exception']) || isset($track['payloadBps'])) self::verifyRate($track['payloadBps'], $track['payloadBytes'], $frames);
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
                && is_numeric($track['seconds']) && abs((float) $track['seconds'] - $frames / 25) <= 1e-6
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
        if (array_key_exists('quality', $row)) {
            self::check(!$ladder && $hasMedia && !isset($row['qualityRejected']) && !isset($row['qualitySkipped']));
            self::verifyQuality($row['quality'], $frames, $row['height']);
        } elseif (isset($row['qualitySkipped'])) {
            self::check(Acceptance::qualityLimit($frames) === $row['qualitySkipped']);
        }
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

    private static function verifyQuality(array $q, int $frames, int $height): void
    {
        self::check(($q['frames'] ?? null) === $frames && ($q['durationUs'] ?? null) === $frames * 40000
            && ($q['startUs'] ?? null) === 0 && ($q['segmentMs'] ?? null) === 3200
            && in_array($q['alignment'] ?? null, ['inconclusive', 'neighbor_check'], true)
            && ($q['scaling'] ?? null) === 'none' && in_array($q['vmaf']['status'] ?? null, ['measured', 'skipped'], true));
        $format = $q['format'];
        self::check($format['width'] === intdiv($height * 16, 9) && $format['height'] === $height
            && $format['pixelFormat'] === 'yuv420p' && is_string($q['ffmpeg']) && trim($q['ffmpeg']) !== ''
            && ($format['color_range'] ?? null) === 'tv' && ($format['color_space'] ?? null) === 'bt709');
        // F17 reports unknown when neither frames nor stream metadata carry the tag.
        foreach (['color_primaries', 'color_transfer'] as $field) {
            self::check(in_array($format[$field] ?? null, ['bt709', 'unknown'], true));
        }
        $model = $q['vmaf']['model'];
        $measured = $q['vmaf']['status'] === 'measured';
        self::check($model === 'vmaf_v0.6.1' && ($measured ? $q['vmaf']['reason'] === null
            : in_array($q['vmaf']['reason'], ['filter_missing', 'model_missing'], true))
            && self::objectMatches($q['diagnostics'], ['model' => $model, 'windowMs' => 3200,
                'framePairing' => $q['alignment'], 'scaling' => 'none', 'sameSource' => true]));
        $names = $measured ? ['ssim', 'psnrDb', 'vmaf'] : ['ssim', 'psnrDb'];
        $segments = $q['segments'];
        $window = intdiv($q['segmentMs'] * 25, 1000);
        self::check(self::isList($segments) && count($segments) === intdiv($frames + $window - 1, $window)
            && count($q['overall']) === count($names) && count($q['segmentP05']) === count($names));
        $means = $weights = [];
        foreach ($segments as $i => $segment) {
            $start = $i * $window;
            $length = min($frames - $start, $window);
            self::check($segment['startUs'] === $start * 40000 && $segment['endUs'] === ($start + $length) * 40000
                && $segment['frames'] === $length && count($segment['metrics']) === count($names));
            foreach ($names as $name) {
                $mean = self::metric($name, $segment['metrics'][$name], $length);
                $means[$name][] = $mean;
                // F17 pools PSNR as normalized error, not as arithmetic decibels.
                $weights[$name][] = $length * ($name === 'psnrDb' ? 10 ** (-$mean / 10) : $mean);
            }
        }
        foreach ($names as $name) {
            $mean = self::metric($name, $q['overall'][$name], $frames);
            $pooled = array_sum($weights[$name]) / $frames;
            if ($name === 'psnrDb') $pooled = $pooled == 0 ? INF : -10 * log10($pooled);
            sort($means[$name], SORT_NUMERIC);
            $low = $means[$name][intdiv(count($segments) - 1, 20)];
            self::check(($mean === $pooled || abs($mean - $pooled) <= 1e-9)
                && self::same($q['segmentP05'][$name], $low === INF ? 'inf' : $low));
        }
    }

    /** Frame percentiles are not recoverable from segment averages. */
    private static function metric(string $name, array $stats, int $frames): float
    {
        self::check(count($stats) === 2);
        foreach (['mean', 'p05'] as $key) {
            $value = $stats[$key];
            if ($name === 'psnrDb' && $value === 'inf') continue;
            self::check((is_int($value) || is_float($value)) && is_finite($value) && match ($name) {
                'ssim' => $value >= -1 && $value <= 1,
                'psnrDb' => $value >= 0,
                'vmaf' => $value >= 0 && $value <= 100,
            });
        }
        $mean = $stats['mean'] === 'inf' ? INF : (float) $stats['mean'];
        $low = $stats['p05'] === 'inf' ? INF : (float) $stats['p05'];
        self::check(($frames !== 1 || $mean === $low) && ($mean !== INF || $low === INF)
            && ($frames > 20 || $low <= $mean + 1e-12)
            && ($name !== 'psnrDb' || $low !== INF || $mean === INF
                || ($frames > 20 && $mean + 1e-9 >= 10 * log10($frames / intdiv($frames - 1, 20)))));
        return $mean;
    }

    private static function check(bool $condition): void
    {
        if (!$condition) throw new \UnexpectedValueException('observation_evidence_mismatch');
    }
}
