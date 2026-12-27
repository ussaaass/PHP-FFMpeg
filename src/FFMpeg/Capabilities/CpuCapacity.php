<?php

declare(strict_types=1);

namespace FFMpeg\Capabilities;

use Symfony\Component\Process\Process;

/** Visible CPU limits are observations, not a reservation. */
final class CpuCapacity
{
    private const UNKNOWN = ['physical' => null, 'logical' => null, 'affinity' => null, 'quota' => null];

    public function inspect(): array
    {
        if (PHP_OS_FAMILY === 'Linux') {
            return self::linux(static fn (string $path) => @file_get_contents($path));
        }
        if (PHP_OS_FAMILY === 'Darwin') {
            $process = new Process(['/usr/sbin/sysctl', '-n', 'hw.physicalcpu', 'hw.logicalcpu'], null, null, null, 2);
            try {
                if ($process->run() === 0 && preg_match('/^([1-9]\d*)\s+([1-9]\d*)$/', trim($process->getOutput()), $m)) {
                    return ['physical' => (int) $m[1], 'logical' => (int) $m[2]] + self::UNKNOWN;
                }
                // Restricted macOS processes can still query online logical CPUs via sysconf.
                $online = new Process(['/usr/bin/getconf', '_NPROCESSORS_ONLN'], null, null, null, 2);
                if ($online->run() === 0 && preg_match('/^[1-9]\d*$/D', trim($online->getOutput()))) {
                    return ['logical' => (int) trim($online->getOutput())] + self::UNKNOWN;
                }
            } catch (\Symfony\Component\Process\Exception\RuntimeException $e) {
                return self::UNKNOWN;
            }
        }
        return self::UNKNOWN;
    }

    /** @internal */
    public static function linux(callable $read): array
    {
        $result = self::UNKNOWN;
        $pairs = [];
        $logical = $known = 0;
        foreach (preg_split('/\n\s*\n/', trim((string) $read('/proc/cpuinfo'))) as $cpu) {
            if (!preg_match('/^processor\h*:\h*\d+/m', $cpu)) continue;
            ++$logical;
            if (preg_match('/^physical id\h*:\h*(\d+)/m', $cpu, $package) && preg_match('/^core id\h*:\h*(\d+)/m', $cpu, $core)) {
                ++$known;
                $pairs[$package[1].':'.$core[1]] = true;
            }
        }
        if ($logical) $result['logical'] = $logical;
        if ($known && $known === $logical) $result['physical'] = count($pairs);
        $result['affinity'] = self::affinity((string) $read('/proc/self/status'));
        if (!preg_match('~^0::(/[^\n]*)$~m', (string) $read('/proc/self/cgroup'), $m) || in_array('..', explode('/', $m[1]), true)) return $result;
        $root = '/sys/fs/cgroup';
        $dir = $root.rtrim($m[1], '/');
        // A parent may limit a child whose own cpu.max is unlimited.
        while (true) {
            $max = trim((string) $read($dir.'/cpu.max'));
            if (preg_match('/^([1-9]\d*)\s+([1-9]\d*)$/', $max, $values)) {
                $result['quota'] = min($result['quota'] ?? INF, (float) $values[1] / (int) $values[2]);
            }
            if ($dir === $root) break;
            $dir = dirname($dir);
        }
        return $result;
    }

    private static function affinity(string $status): ?int
    {
        if (!preg_match('/^Cpus_allowed_list:\h*([0-9,-]+)$/m', $status, $m)) return null;
        $total = 0;
        $last = -1;
        foreach (explode(',', $m[1]) as $range) {
            if (!preg_match('/^(\d+)(?:-(\d+))?$/', $range, $ids)) return null;
            $start = (int) $ids[1];
            if ($start <= $last) return null;
            $last = (int) ($ids[2] ?? $ids[1]);
            if ($last < $start) return null;
            $total += $last - $start + 1;
        }
        return $total;
    }
}
