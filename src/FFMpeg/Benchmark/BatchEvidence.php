<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

/** @internal Derive metrics only from observed intervals, packet totals and F17 measurements. */
final class BatchEvidence
{
    public function __construct(private array $p, private string $version, private array $sample) {}

    public static function demand(bool $valid): void
    {
        if (!$valid) throw new \UnexpectedValueException('Contradictory batch evidence.');
    }

    private static function instant(mixed $ns, int $min, int $max): void
    {
        self::demand(is_int($ns) && $ns >= $min && $ns <= $max);
    }

    public function analyze(array $batch, array $ids, array $settings, int $previous, int $until): array
    {
        self::demand(array_keys($batch) === ['queued', 'tasks', 'samples', 'closed', 'stop']);
        $queued = $batch['queued'];
        $closed = $batch['closed'];
        self::instant($queued, $previous, $until);
        self::instant($closed, $queued, $until);
        $stop = $batch['stop'];
        self::demand(in_array($stop, [null, 'deadline', 'cancelled'], true)
            && ($stop !== 'deadline' || $closed >= $this->p['deadline'] * 1000000000));
        $tasks = $batch['tasks'];
        self::demand(array_keys($tasks) === array_slice($ids, 0, count($tasks)) && (count($tasks) === count($ids) || $stop));
        $starts = $ends = $events = $observations = [];
        $goodFrames = $activeNs = $success = 0;
        $cpu = 0.0;
        $cursor = $attemptEnd = $queued;
        foreach ($tasks as $id => $task) {
            self::demand(is_array($task) && isset($task['start'], $task['queueNs'], $task['lastLive'], $task['end'])
                && array_key_exists('error', $task));
            self::instant($task['start'], $cursor, min($closed, $this->p['deadline'] * 1000000000));
            $cursor = $task['start'];
            self::instant($task['end'], $cursor + 1, $closed);
            self::instant($task['lastLive'], $cursor, $task['end']);
            self::demand($task['queueNs'] === $cursor - $queued);
            $attemptEnd = max($attemptEnd, $task['end']);
            if ($task['error'] === 'launch') {
                self::demand($task['lastLive'] === $cursor && !array_diff(array_keys($task),
                    ['start', 'queueNs', 'lastLive', 'end', 'error']));
                $cursor = $task['end'];
                continue;
            }
            $starts[] = $cursor;
            $ends[] = $task['end'];
            if ($task['lastLive'] > $cursor) {
                $events[] = [$cursor, 1];
                $events[] = [$task['lastLive'], -1];
            }
            $activeNs += $task['end'] - $cursor;
        }
        sort($events);
        $peak = $active = 0;
        foreach ($events as [$at, $delta]) {
            $active += $delta;
            $peak = max($peak, $active);
        }
        $spanNs = $starts ? max($ends) - min($starts) : 0;
        $last = $queued;
        $concurrentRssBytes = null;
        $byTask = [];
        foreach ($batch['samples'] as $sample) {
            self::instant($sample['at'], $last, $closed);
            $last = $sample['at'] + 100000000;
            self::demand(is_array($sample['rss']) && count($sample['rss']) > 0);
            foreach ($sample['rss'] as $id => $bytes) {
                self::demand(isset($tasks[$id]) && $tasks[$id]['error'] !== 'launch');
                self::instant($sample['at'], $tasks[$id]['start'], $tasks[$id]['lastLive']);
                self::instant($bytes, 1, 1099511627776);
                $byTask[$id] = max($byTask[$id] ?? 0, $bytes);
            }
            if (count($sample['rss']) === count(array_filter($tasks, static fn ($t) => $t['error'] !== 'launch' && $t['start'] <= $sample['at'] && $t['end'] > $sample['at']))) {
                $concurrentRssBytes = max($concurrentRssBytes ?? 0, array_sum($sample['rss']));
            }
        }
        $inspection = $attemptEnd;
        foreach ($ids as $id) {
            if (!isset($tasks[$id])) {
                $observations[$id] = ['status' => 'skipped', 'reason' => $stop];
                continue;
            }
            $task = $tasks[$id];
            $obs = $this->observation($task, $settings, $byTask[$id] ?? null, $inspection, $closed, $stop);
            $observations[$id] = $obs;
            if ($task['error'] === 'launch') continue;
            if (($task['usage']['userSeconds'] ?? null) === null) $cpu = null;
            elseif ($cpu !== null) $cpu += $task['usage']['userSeconds'] + $task['usage']['systemSeconds'];
            if ($obs['status'] === 'passed') {
                ++$success;
                $goodFrames += $obs['outputFrames'];
            }
        }
        $width = count($ids);
        $status = match (true) {
            $stop !== null => $stop, $success !== $width => 'failed', $peak !== $width => 'overlap_unverified', default => 'passed',
        };
        return compact('observations', 'peak', 'concurrentRssBytes', 'spanNs', 'goodFrames', 'status') + [
            'aggregateFps' => $spanNs ? $goodFrames * 1e9 / $spanNs : null,
            'cpuPercent' => $cpu !== null && $spanNs ? $cpu * 1e11 / $spanNs : null,
            'effectiveWidth' => $spanNs ? $activeNs / $spanNs : null, 'processesStarted' => count($starts)];
    }

    private function observation(array $t, array $settings, ?int $sampled, int &$inspection, int $closed, ?string $stop): array
    {
        $p = $this->p;
        $allowed = ['start', 'queueNs', 'lastLive', 'end', 'exit', 'error', 'usage', 'checkStart', 'media', 'checked', 'quality', 'finished'];
        self::demand(!array_diff(array_keys($t), $allowed));
        $error = $t['error'];
        $encodeNs = $t['end'] - $t['start'];
        $queueNs = $t['queueNs'];
        $limit = $p['timeout'] * 1000000000;
        self::demand(in_array($error, [null, 'timeout', 'cancelled', 'deadline', 'disk_limit', 'encode', 'inspection', 'quality', 'launch'], true));
        if ($error === 'launch') {
            $attemptNs = $encodeNs;
            return ['status' => 'failed', 'reason' => $error] + compact('queueNs', 'attemptNs');
        }
        self::demand(is_int($t['exit']) && $t['exit'] >= -1 && $t['exit'] <= 255);
        if ($error === 'encode') self::demand($t['exit'] !== 0);
        if (isset($t['checkStart'])) self::demand($t['exit'] === 0);
        if (!isset($t['checkStart'])) self::demand(!isset($t['checked']) && !isset($t['finished']) && !isset($t['media']) && !isset($t['quality']));
        self::demand(isset($t['media']) === isset($t['checked']));
        if ($error === 'inspection') self::demand(!isset($t['media']));
        if ($error === 'disk_limit') self::demand(!isset($t['checkStart']));
        if (isset($t['quality'])) self::demand($error === null);
        $u = $t['usage'];
        self::demand(is_int($t['exit']) && ($t['exit'] !== 0 || $error !== 'encode') && $u['sampledRssBytes'] === $sampled
            && $u['deviceSessions'] === null && $u['diskReadBytes'] === null && $u['diskWriteBytes'] === null);
        if ($u['maxRssBytes'] !== null) self::instant($u['maxRssBytes'], 1, 1099511627776);
        if ($u['userSeconds'] === null) {
            self::demand($u['systemSeconds'] === null && $u['cpuPercent'] === null);
        } else {
            self::demand(QualityEvidence::number($u['userSeconds'], 0, 100000) && QualityEvidence::number($u['systemSeconds'], 0, 100000)
                && $u['cpuPercent'] === ($u['userSeconds'] + $u['systemSeconds']) * 1e11 / $encodeNs);
        }
        $wallNs = ($t['finished'] ?? $t['end']) - $t['start'];
        self::demand($wallNs <= $limit || $error !== null);
        if ($error === 'timeout') self::demand($wallNs >= $limit);
        if (in_array($error, ['deadline', 'cancelled'], true)) self::demand($error === $stop);
        if (isset($t['checkStart'])) {
            self::instant($t['checkStart'], $inspection, $closed);
            self::instant($t['finished'], $t['checkStart'], $closed);
            if (isset($t['checked'])) self::instant($t['checked'], $t['checkStart'], $t['finished']);
            $inspection = $t['finished'];
        }
        $base = compact('queueNs', 'encodeNs', 'wallNs') + $u;
        if ($error !== null) {
            if (isset($t['media'])) BenchmarkHost::checkMedia($t['media'], $p, $settings['codec']);
            self::demand($error !== 'quality' || ($p['quality'] && isset($t['media'])));
            self::demand($error !== 'inspection' || isset($t['checkStart']));
            return ['status' => 'failed', 'reason' => $error] + $base;
        }
        self::demand($t['exit'] === 0 && $encodeNs < $limit && $wallNs <= $limit && $t['lastLive'] > $t['start']
            && isset($t['checked']) && $p['quality'] === array_key_exists('quality', $t));
        $m = $t['media'];
        BenchmarkHost::checkMedia($m, $p, $settings['codec']);
        self::demand($m['bytes'] <= (int) $settings['args'][count($settings['args']) - 2]);
        $frames = $m['packets'];
        $seconds = $m['stream']['duration_ts'] / 90000;
        $metrics = $base + ['requestedBackend' => $settings['backend'], 'actualBackend' => $settings['backend'],
            'inputFrames' => $this->sample['frames'], 'outputFrames' => $frames, 'duration' => $seconds,
            'fps' => $frames * 1e9 / $encodeNs, 'speed' => $seconds * 1e9 / $encodeNs,
            'payloadBytes' => $m['payload'], 'packagedBytes' => $m['bytes'], 'payloadBps' => 8 * $m['payload'] / $seconds,
            'packagedBps' => 8 * $m['bytes'] / $seconds, 'inspectNs' => $t['checked'] - $t['checkStart'],
            'qualityNs' => $p['quality'] ? $t['finished'] - $t['checked'] : null];
        $metrics += $p['quality'] ? QualityEvidence::verify($t['quality'], $p, $this->version)
            : ['ssim' => null, 'psnrDb' => null, 'vmaf' => null];
        $reason = $p['quality'] && $t['quality']['alignment'] !== 'neighbor_check' ? 'inconclusive' : QualityEvidence::matchTarget($p, $metrics);
        return ['status' => $reason ? 'rejected' : 'passed', 'reason' => $reason] + $metrics;
    }
}
