<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

final class BenchmarkStatistics
{
    /** Population distribution, nearest rank tails. Missing samples are counted, never imputed. */
    public static function describe(array $values): array
    {
        $series = [];
        foreach ($values as $v) {
            if ($v === null) continue;
            if ((!is_float($v) && !is_int($v)) || !is_finite($v)) throw new \InvalidArgumentException('Invalid measurement.');
            $series[] = $v;
        }
        sort($series, SORT_NUMERIC);
        $n = count($series);
        $mean = $n ? array_sum($series) / $n : null;
        $sd = $n ? sqrt(array_sum(array_map(static fn ($x) => ($x - $mean) ** 2, $series)) / $n) : null;
        $cv = $mean ? $sd / abs($mean) : null;
        return ['count' => $n, 'missing' => count($values) - $n, 'min' => $series[0] ?? null, 'max' => $n ? $series[$n - 1] : null,
            'mean' => $mean, 'median' => $n ? ($series[intdiv($n - 1, 2)] + $series[intdiv($n, 2)]) / 2 : null,
            'sd' => $sd, 'cv' => $cv, 'p50' => $n ? $series[intdiv($n - 1, 2)] : null,
            'p95' => $n ? $series[intdiv($n * 95 - 1, 100)] : null];
    }

    public static function group(array $rounds, int $width, ?float $baseline): array
    {
        $tasks = $frames = $time = $passed = 0;
        $series = [];
        $valid = true;
        foreach ($rounds as $round) {
            $tasks += $width;
            $valid = $valid && $round['status'] === 'passed';
            $frames += $round['goodFrames'];
            $time += $round['spanNs'];
            foreach (['aggregateFps', 'concurrentRssBytes', 'effectiveWidth', 'peak', 'cpuPercent'] as $key) {
                $series[$key][] = $round[$key];
            }
            foreach ($round['observations'] as $job) {
                if ($job['status'] !== 'passed') continue;
                ++$passed;
                foreach (['fps', 'speed', 'queueNs', 'encodeNs', 'wallNs', 'payloadBps', 'packagedBps', 'packagedBytes',
                    'payloadBytes', 'maxRssBytes', 'sampledRssBytes', 'userSeconds', 'systemSeconds', 'ssim', 'psnrDb', 'vmaf'] as $key) {
                    $value = $job[$key];
                    $series[$key][] = $value === 'inf' ? null : $value;
                }
            }
        }
        $stats = array_map([self::class, 'describe'], $series);
        $weighted = $time ? $frames * 1e9 / $time : null;
        $speedup = $valid && $baseline && $weighted ? $weighted / $baseline : null;
        return ['rounds' => count($rounds), 'tasks' => $tasks, 'passed' => $passed, 'failed' => $tasks - $passed,
            'failureRate' => ($tasks - $passed) / $tasks, 'distributions' => $stats, 'weightedFps' => $weighted,
            'perTaskFps' => $weighted === null ? null : $weighted / $width, 'speedup' => $speedup,
            'efficiency' => $speedup === null ? null : $speedup / $width,
            'unstable' => count($rounds) >= 3 && ($stats['aggregateFps']['cv'] ?? 0) > 0.10];
    }
}
