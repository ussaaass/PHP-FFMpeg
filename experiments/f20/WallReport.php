<?php

declare(strict_types=1);

namespace F20;

/** Rebuild the wall workload verdict from the recorded iterations. */
final class WallReport
{
    private int $count = 0;
    private int $passed = 0;
    private int $sessions = 0;
    private int $fallbacks = 0;
    private int $auditedVideoFrames = 0;
    private bool $released = true;
    private float $elapsed = 0.0;
    private array $windows = [];

    public function __construct(private int $seconds, private int $frames, private bool $packetEvidence = false) {}

    public static function passes(array $row, int $frames, bool $packetEvidence = false): bool
    {
        $run = $row['execution'];
        $ids = $row['ladder'] ? ['top', 'low'] : ['top'];
        $lengths = array_fill(0, intdiv($frames + 79, 80), 80);
        $lengths[array_key_last($lengths)] = ($frames - 1) % 80 + 1;
        $expected = range(0, $frames - 1, 80);
        $encoders = array_fill(0, count($ids), $row['codec'].'_videotoolbox');
        $encoders[] = 'aac';
        if ($run['status'] !== 'success' || $run['actualBackend'] !== 'videotoolbox' || $run['trial'] !== 'passed'
            || $run['encoders'] !== $encoders || $run['fallback'] || $run['retryCount'] !== 0 || $run['encodeMs'] <= 0
            || $row['issues'] !== [] || !$row['budgetReleased'] || ($row['deliveryVerified'] ?? null) !== true
            || ($row['receipts'] ?? null) !== count($lengths) * count($encoders)
            || ($row['avAligned'] ?? null) !== true || ($row['renditionAlignmentMatched'] ?? null) !== true
            || array_keys($row['checks'] ?? []) !== $ids || count($row['timeline'] ?? []) !== count($encoders)) return false;

        foreach ($ids as $id) {
            $check = $row['checks'][$id];
            $keys = $check['actualKeyframes'] ?? [];
            $idr = $check['idrFrames'] ?? [];
            if (!self::frameNumbers($keys, $frames) || !self::frameNumbers($idr, $frames) || ($check['frames'] ?? null) !== $frames
                || ($check['expectedFrames'] ?? null) !== $frames || ($check['gop'] ?? null) !== 80
                || ($check['keyframes'] ?? null) !== $keys || ($check['expectedKeyframes'] ?? null) !== $expected
                || ($check['missingKeyframes'] ?? null) !== [] || ($check['reasons'] ?? null) !== []
                || array_diff($expected, $keys) || array_diff($expected, $idr) || array_diff($idr, $keys)
                || ($check['extraKeyframes'] ?? null) !== array_values(array_diff($keys, $expected))
                || ($check['strictGopMatched'] ?? null) !== ($keys === $expected)
                || ($check['segmentFrames'] ?? null) !== $lengths || ($check['decodedFrames'] ?? null) !== $lengths
                || ($check['segmentCount'] ?? null) !== count($lengths)
                || ($check['boundaryIdr'] ?? null) !== array_fill(0, count($lengths), true)
                || !Acceptance::fragmentVerified($check)) return false;
            $previous = null;
            $max = 0;
            foreach ([...$keys, $frames] as $key) {
                if (!is_int($key) || ($previous !== null && $key <= $previous) || $key < 0) return false;
                $max = max($max, $key - ($previous ?? 0));
                $previous = $key;
            }
            if ($max > 80 || ($check['maxGopFrames'] ?? null) !== $max) return false;
            if ($packetEvidence) {
                $packets = $check['packetTiming'] ?? [];
                if (!is_array($packets) || count($packets) !== $frames || $idr !== $keys) return false;
                $audit = SegmentAudit::evaluate($frames, $keys, $lengths, $packets, $check['boundaryIdr'], $check['decodedFrames'], true);
                if ($audit['reasons']) return false;
            }
            $timing = $row['timeline'][$id] ?? [];
            $scale = $timing[0] ?? null;
            $ticks = $timing[1] ?? null;
            if (!is_int($scale) || $scale < 25 || $scale % 25
                || $ticks !== array_map(static fn (int $length): int => $length * intdiv($scale, 25), $lengths)) return false;
        }
        $scale = $row['timeline']['en'][0] ?? null;
        $ticks = $row['timeline']['en'][1] ?? null;
        if ($scale !== 48000 || !is_array($ticks) || array_values($ticks) !== $ticks || count($ticks) !== count($lengths)) return false;
        $cursor = 0;
        foreach ($ticks as $i => $duration) {
            if (!is_int($duration) || $duration <= 0) return false;
            $cursor += $duration;
            if (abs($cursor - min($frames, 80 * ($i + 1)) * 1920) > 1024) return false;
        }
        $audio = $row['audio'] ?? [];
        return $cursor === $frames * 1920 && ($audio['ticks'] ?? null) === $cursor
            && ($audio['timescale'] ?? null) === $scale && ($audio['segments'] ?? null) === count($lengths);
    }

    private static function frameNumbers(mixed $frames, int $limit): bool
    {
        if (!is_array($frames) || array_values($frames) !== $frames) return false;
        foreach ($frames as $frame) if (!is_int($frame) || $frame < 0 || $frame >= $limit) return false;
        return true;
    }

    public function add(array $row): void
    {
        $run = $row['execution'] ?? [];
        $iteration = $this->count + 1;
        $end = $row['elapsedSeconds'] ?? null;
        $duration = $row['iterationSeconds'] ?? null;
        self::require(self::seconds($end) && self::seconds($duration) && $duration > 0);
        // The original schema-2 producer sampled the end twice. New rows record the exact start.
        $start = $row['startSeconds'] ?? $end - $duration;
        self::require(self::seconds($start) && $start >= $this->elapsed && $start < $this->seconds
            && $end > $this->elapsed && $duration <= $end - $start + 1e-9
            && !$this->mustStop() && $iteration <= $this->limit());
        self::require(($row['type'] ?? null) === 'load' && ($row['iteration'] ?? null) === $iteration
            && ($row['expectedFrames'] ?? null) === $this->frames && ($row['layout'] ?? null) === 'shared'
            && ($row['codec'] ?? null) === (intdiv($this->count, 2) % 2 ? 'hevc' : 'h264')
            && ($row['ladder'] ?? null) === (bool) ($this->count % 2)
            && is_bool($row['budgetReleased'] ?? null) && is_array($row['issues'] ?? null)
            && ($run['policy'] ?? null) === 'hardware_required' && ($run['requestedBackend'] ?? null) === 'videotoolbox'
            && array_key_exists('actualBackend', $run) && in_array($run['actualBackend'], [null, 'software', 'videotoolbox'], true)
            && in_array($run['trial'] ?? null, ['unattempted', 'unknown', 'passed', 'failed'], true)
            && in_array($run['status'] ?? null, ['success', 'failed'], true) && is_array($run['encoders'] ?? null)
            && is_bool($run['fallback'] ?? null) && is_int($run['retryCount'] ?? null)
            && $run['retryCount'] === (int) $run['fallback'] && array_key_exists('encodeMs', $run)
            && ($run['encodeMs'] === null || (self::seconds($run['encodeMs']) && $run['encodeMs'] / 1000 <= $duration)));
        $attempts = $run['attempts'] ?? [];
        self::require(is_array($attempts) && array_values($attempts) === $attempts && count($attempts) <= 2);
        $last = $attempts[array_key_last($attempts)] ?? [];
        $final = $last['report'] ?? [];
        if ($final instanceof \JsonSerializable) $final = $final->jsonSerialize();
        $settings = $final['settings'] ?? [];
        self::require(($final['status'] ?? 'failed') === $run['status']
            && ($settings['backend'] ?? null) === $run['actualBackend']
            && array_column($settings['tracks'] ?? [], 'encoder') === $run['encoders']
            && ($final['elapsedMs']['encode'] ?? null) === $run['encodeMs']
            && $run['fallback'] === (count($attempts) === 2)
            && (!$attempts || ($attempts[0]['backend'] ?? null) === 'videotoolbox')
            && (!$run['fallback'] || ($last['backend'] ?? null) === 'software'));
        $first = $attempts[0]['report'] ?? [];
        if ($first instanceof \JsonSerializable) $first = $first->jsonSerialize();
        $failure = $run['hardwareFailure'] ?? null;
        $trial = match (true) {
            !$attempts => 'unattempted',
            $failure !== null => 'failed',
            isset($first['elapsedMs']['restore']) || isset($first['elapsedMs']['encode'])
                || ($first['failure']['stage'] ?? null) === 'restore' => 'passed',
            default => 'unknown',
        };
        self::require($run['trial'] === $trial && ($failure === null || (($failure['reason'] ?? null) === 'hardware_trial_failed'
            && ($first['failure']['stage'] ?? null) === 'preflight')));
        if ($run['status'] === 'success') {
            self::require(count($final['artifacts']['receipts'] ?? []) === ($row['receipts'] ?? null));
        }
        if ($row['budgetReleased']) {
            self::require(($row['remainingJobs'] ?? null) === 1 && ($row['remainingHardwareSlots'] ?? null) === 3);
        }
        if ($this->packetEvidence) {
            self::require(abs($duration - ($end - $start)) <= 1e-9 && !$run['fallback']);
            ObservationEvidence::execution($row, $this->frames, 720, 2500000, $row['ladder'], 'shared', $duration);
        } else {
            self::require(!isset($row['checks']['top']['packetTiming']));
        }
        $valid = self::passes($row, $this->frames, $this->packetEvidence);
        self::require(($row['status'] ?? null) === ($valid ? 'passed' : 'failed'));
        if ($this->packetEvidence) {
            foreach ($row['checks'] ?? [] as $track) {
                if (!isset($track['packetTiming'])) continue;
                self::require(is_array($track['packetTiming']) && count($track['packetTiming']) === ($track['frames'] ?? null));
                $this->auditedVideoFrames += $track['frames'];
            }
        }
        $bucket = (int) floor($start / 30);
        $this->windows[$bucket] ??= ['startSeconds' => $start, 'jobs' => 0, 'frames' => 0, 'errors' => 0,
            'sessionFailures' => 0, 'encodeFailures' => 0, 'encodeSeconds' => 0.0];
        $window = &$this->windows[$bucket];
        ++$window['jobs'];
        if ($valid) {
            ++$this->passed;
            $window['frames'] += $this->frames;
            $window['encodeSeconds'] += $run['encodeMs'] / 1000;
        } else {
            ++$window['errors'];
            if ($run['trial'] === 'failed') {
                ++$this->sessions;
                ++$window['sessionFailures'];
            } elseif (isset($run['settings']) || $run['actualBackend']) ++$window['encodeFailures'];
        }
        ++$this->count;
        $this->elapsed = $window['endSeconds'] = $end;
        $window['encodingFps'] = $window['encodeSeconds'] ? $window['frames'] / $window['encodeSeconds'] : null;
        $window['endToEndFps'] = $window['frames'] / ($end - $window['startSeconds']);
        $this->released = $this->released && $row['budgetReleased'];
        $this->fallbacks += (int) $run['fallback'];
    }

    public function mustStop(): bool
    {
        return !$this->released || $this->count - $this->passed >= 3;
    }

    public function limit(): int
    {
        return min(10000, $this->seconds * 25);
    }

    public function summary(float $elapsed, bool $cancelled): array
    {
        self::require(self::seconds($elapsed) && $elapsed >= $this->elapsed);
        $reason = match (true) {
            $cancelled => 'cancelled',
            $this->mustStop() => 'safety_stop',
            $elapsed >= $this->seconds && $this->count > 0 => 'time_limit',
            $this->count === $this->limit() => 'iteration_limit',
            default => throw new \UnexpectedValueException('premature_wall_stop'),
        };
        $complete = $reason === 'time_limit';
        $ok = $complete && $this->count === $this->passed && !$this->fallbacks && $this->passed >= 4;
        return ['type' => 'summary', 'profile' => 'wall', 'total' => $this->count, 'passed' => $this->passed,
            'failed' => $this->count - $this->passed, 'incomplete' => (int) !$complete, 'complete' => $complete,
            'requestedSeconds' => $this->seconds, 'elapsedSeconds' => $elapsed, 'frames' => $this->passed * $this->frames,
            'stopReason' => $reason, 'sessionFailures' => $this->sessions, 'windows' => $this->windows,
            'budgetReleased' => $this->released, 'fallbacks' => $this->fallbacks, 'thermalMeasured' => false,
            'modePassed' => $ok, 'exitCode' => (int) !$ok]
            + ($this->packetEvidence ? ['auditedVideoFrames' => $this->auditedVideoFrames] : []);
    }

    public static function fromHeader(array $header): self
    {
        self::require(array_key_exists('expectedRows', $header) && $header['expectedRows'] === null
            && ($header['caseIds'] ?? null) === [] && ($header['frames'] ?? null) === 89 && ($header['fps'] ?? null) === 25
            && ($header['segmentSeconds'] ?? null) === 3.2 && ($header['depth'] ?? null) === 8
            && ($header['threads'] ?? null) === 2 && ($header['repeat'] ?? null) === 1
            && ($header['manifest']['hardware'] ?? null) === 'videotoolbox'
            && ($header['manifest']['strictSoftwareFallbackDisabled'] ?? null) === true);
        foreach (['strictGop', 'matrix', 'diagnose', 'texture', 'stress'] as $flag) {
            self::require(($header[$flag] ?? null) === false);
        }
        foreach (['os', 'cpu', 'php', 'ffmpeg', 'ffprobe'] as $field) {
            self::require(is_string($header[$field] ?? null) && $header[$field] !== '');
        }
        $target = $header['wallTarget'] ?? null;
        self::require(is_int($target) && $target >= 1 && $target <= 3600);
        $audit = $header['wallAudit'] ?? null;
        self::require($audit === null || $audit === 'media_with_packet_timing');
        return new self($target, $header['frames'], $audit !== null);
    }

    public function verify(array $actual, bool $legacy): array
    {
        self::require(!$legacy || !$this->packetEvidence);
        self::require(self::seconds($actual['elapsedSeconds'] ?? null));
        $expected = $this->summary($actual['elapsedSeconds'], ($actual['stopReason'] ?? null) === 'cancelled');
        if ($legacy && $expected['stopReason'] === 'cancelled') {
            $expected['incomplete'] = (int) ($expected['elapsedSeconds'] < $this->seconds);
        }
        if ($legacy && is_array($actual['windows'] ?? null) && array_keys($actual['windows']) === array_keys($expected['windows'])) {
            foreach ($expected['windows'] as $id => &$window) {
                $original = $actual['windows'][$id]['startSeconds'] ?? null;
                self::require(self::seconds($original) && abs($original - $window['startSeconds']) < 0.001
                    && (int) floor($original / 30) === $id && $original < $window['endSeconds']);
                $window['startSeconds'] = $original;
                $window['endToEndFps'] = $window['frames'] / ($window['endSeconds'] - $original);
            }
            unset($window);
        }
        self::require(self::matches($expected, $actual));
        return $actual;
    }

    private static function matches(mixed $expected, mixed $actual): bool
    {
        if (is_array($expected)) {
            if (!is_array($actual) || count($expected) !== count($actual)) return false;
            foreach ($expected as $key => $value) {
                if (!array_key_exists($key, $actual) || !self::matches($value, $actual[$key])) return false;
            }
            return true;
        }
        if (is_float($expected)) return self::seconds($actual) && abs($actual - $expected) <= 1e-12 * max(1, abs($expected));
        return $expected === $actual;
    }

    private static function seconds(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value) && $value >= 0;
    }

    private static function require(bool $valid): void
    {
        if (!$valid) throw new \UnexpectedValueException('invalid_wall_report');
    }
}
