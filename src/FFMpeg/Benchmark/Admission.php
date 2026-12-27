<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

use FFMpeg\Format\Hls\Vod\TranscodeBudget;

/** @internal One parent-owned ledger. A batch is admitted as a whole or not at all. */
final class Admission
{
    private TranscodeBudget $budget;
    private array $leases = [];

    public function __construct(private array $p, array $environment, int $referenceBytes)
    {
        $c = $environment['capacity'];
        $cpu = max(1, (int) min($p['cpuSlots'], $c['logical'] ?? 1, $c['quota'] ?? INF, $c['affinity'] ?? INF));
        $ram = min($p['memoryMiB'] * 1048576, $environment['memoryLimit'] ?? PHP_INT_MAX);
        $this->budget = new TranscodeBudget(4, 4, $cpu, $p['sessions'], 0, max(1, $ram),
            max(1, $p['diskMiB'] * 1048576 - $referenceBytes));
    }

    public function limits(): array { return $this->budget->limits(); }

    public function request(string $encoder): array
    {
        $hw = BenchmarkPlan::hardware($encoder);
        $threads = $hw ? 1 : $this->p['threads'];
        $pixels = $this->p['height'] * intdiv(16 * $this->p['height'], 9);
        $staging = min(1073741824, 16777216 + 2 * $pixels * $this->p['fps'] * $this->p['seconds']);
        $memory = 134217728 + $pixels * (($hw ? 32 : 96) + 8 * $threads);
        return ['resources' => ['encoderThreads' => ['video' => $threads], 'encoderProcesses' => 1,
            'hardwareEncoders' => $hw ? ['video' => $encoder] : [], 'hardwareDecodeProcesses' => 0,
            'stagingBytes' => $staging, 'memoryBytesPerPipe' => 0], 'memory' => $memory, 'extra' => 1];
    }

    public function acquire(string $encoder, array $ids): bool
    {
        $cost = $this->request($encoder);
        try {
            foreach ($ids as $id) {
                if (!$this->budget->tryAcquire($id, $cost['resources'], $cost['memory'], $cost['extra'])) break;
                $this->leases[] = $id;
            }
        } catch (\LengthException $e) {
            // A single job exceeds the idle limit.
        }
        if ($this->leases === $ids) return true;
        $this->release();
        return false;
    }

    public function release(): void
    {
        foreach ($this->leases as $id) $this->budget->release($id);
        $this->leases = [];
    }
}
