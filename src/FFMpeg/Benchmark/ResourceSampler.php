<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

use Symfony\Component\Process\Process;

/** @internal Simultaneous process snapshots, not sums of independent high-water marks. */
final class ResourceSampler
{
    public static function source(): ?string
    {
        return match (PHP_OS_FAMILY) {
            'Darwin' => 'ps-kib', 'Linux' => 'proc-kib', default => null,
        };
    }

    public static function snapshot(array $pids): array
    {
        $rows = [];
        if (!$pids) return [];
        if (PHP_OS_FAMILY === 'Linux') {
            foreach ($pids as $pid) {
                $status = @file_get_contents('/proc/'.$pid.'/status');
                if (preg_match('/^VmRSS:\s+(\d+) kB/m', (string) $status, $m)) $rows[$pid] = (int) $m[1] * 1024;
            }
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            try {
                $ps = new Process(['/bin/ps', '-o', 'pid=,rss=', '-p', implode(',', $pids)], null, null, null, 0.25);
                $ps->run();
                foreach (explode("\n", $ps->getOutput()) as $line) {
                    if (preg_match('/^\s*(\d+)\s+(\d+)\s*$/D', $line, $m)) $rows[(int) $m[1]] = (int) $m[2] * 1024;
                }
            } catch (\Throwable $e) {
                return [];
            }
        }
        return array_filter(array_intersect_key($rows, array_flip($pids)));
    }

    public static function usage(string $log, int $elapsed, ?int $sampled): array
    {
        $user = $system = $rss = null;
        if (preg_match('/bench:\s+utime=(\d+\.\d+)s\s+stime=(\d+\.\d+)s/', $log, $m)) {
            $user = (float) $m[1];
            $system = (float) $m[2];
        }
        // getrusage ru_maxrss is bytes on Darwin, KiB on Linux. Preserve the raw counter.
        if (in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) && preg_match('/maxrss=([1-9]\d*)Ki?B/i', $log, $m)) {
            $rss = (int) $m[1] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024);
        }
        return ['userSeconds' => $user, 'systemSeconds' => $system, 'maxRssBytes' => $rss,
            'sampledRssBytes' => $sampled, 'cpuPercent' => $user === null ? null : ($user + $system) * 1e11 / $elapsed,
            'diskReadBytes' => null, 'diskWriteBytes' => null, 'deviceSessions' => null];
    }
}
