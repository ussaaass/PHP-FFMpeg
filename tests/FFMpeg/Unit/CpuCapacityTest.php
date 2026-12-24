<?php

namespace Tests\FFMpeg\Unit;

use FFMpeg\Capabilities\CpuCapacity;
use PHPUnit\Framework\TestCase;

final class CpuCapacityTest extends TestCase
{
    public function testLimitsAndPhysicalTopologyAreSeparate(): void
    {
        $files = [
            '/proc/cpuinfo' => "processor: 0\nphysical id: 0\ncore id: 0\n\nprocessor: 1\nphysical id: 0\ncore id: 0\n\nprocessor: 2\nphysical id: 1\ncore id: 0",
            '/proc/self/status' => "Cpus_allowed_list:\t0-1,4\n",
            '/proc/self/cgroup' => "0::/work/job\n",
            '/sys/fs/cgroup/work/job/cpu.max' => 'max 100000',
            '/sys/fs/cgroup/work/cpu.max' => '150000 100000',
            '/sys/fs/cgroup/cpu.max' => '200000 100000',
        ];
        self::assertSame(['physical' => 2, 'logical' => 3, 'affinity' => 3, 'quota' => 1.5], CpuCapacity::linux(fn ($path) => $files[$path] ?? false));
    }

    public function testUnavailableIsUnknown(): void
    {
        self::assertSame(array_fill_keys(['physical', 'logical', 'affinity', 'quota'], null), CpuCapacity::linux(fn () => false));
    }

    public function testPartialTopologyAndInvalidAffinity(): void
    {
        $files = ['/proc/cpuinfo' => 'processor: 0', '/proc/self/status' => 'Cpus_allowed_list: 0-2,2',
            '/proc/self/cgroup' => '0::/', '/sys/fs/cgroup/cpu.max' => '50000 100000'];
        self::assertSame(['physical' => null, 'logical' => 1, 'affinity' => null, 'quota' => 0.5], CpuCapacity::linux(fn ($path) => $files[$path] ?? false));
    }
}
