<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** Admission accounting for one scheduler. Does not launch workers or reserve OS resources. */
final class TranscodeBudget
{
    private array $limits;
    private array $available;
    private array $active = [];

    public function __construct(int $jobs, int $encoderProcesses, int $cpuSlots, int $hardwareEncoders,
        int $hardwareDecodeProcesses, int $memoryBytes, int $stagingBytes)
    {
        if (min($jobs, $encoderProcesses, $memoryBytes, $stagingBytes) < 1
            || min($cpuSlots, $hardwareEncoders, $hardwareDecodeProcesses) < 0) {
            throw new \InvalidArgumentException('Invalid transcode budget.');
        }
        $this->available = $this->limits = compact('jobs', 'encoderProcesses', 'cpuSlots', 'hardwareEncoders',
            'hardwareDecodeProcesses', 'memoryBytes', 'stagingBytes');
    }

    /**
     * Pass an unchanged VodTranscoder::resources() snapshot. Working set excludes in-memory pipe staging.
     * Extra CPU slots cover decoding, scaling and caller overhead beyond software encoder threads.
     * Returns false for temporary contention; a job exceeding an idle budget throws LengthException.
     */
    public function tryAcquire(string $id, array $resources, int $workingSetBytes, int $extraCpuSlots): bool
    {
        $cost = $this->cost($id, $resources, $workingSetBytes, $extraCpuSlots);
        foreach ($cost as $key => $value) if ($value > $this->available[$key]) return false;
        foreach ($cost as $key => $value) $this->available[$key] -= $value;
        $this->active[$id] = $cost;
        return true;
    }

    /** Validate against idle limits without reserving capacity. */
    public function cost(string $id, array $resources, int $workingSetBytes, int $extraCpuSlots): array
    {
        if (isset($this->active[$id])) throw new \LogicException('Job already active.');
        $threads = $resources['encoderThreads'] ?? null;
        $resources += ['hardwareEncoders' => [], 'hardwareDecodeProcesses' => 0];
        $hardware = $resources['hardwareEncoders'];
        $decode = $resources['hardwareDecodeProcesses'];
        $processes = $resources['encoderProcesses'] ?? null;
        $staging = $resources['stagingBytes'] ?? null;
        $pipe = $resources['memoryBytesPerPipe'] ?? null;
        if ($id === '' || $workingSetBytes < 1 || $extraCpuSlots < 0 || !is_array($threads) || !$threads || count($threads) > 64
            || !is_array($hardware) || array_diff_key($hardware, $threads)
            || !is_int($processes) || $processes < 1 || $processes > count($threads)
            || !is_int($decode) || $decode < 0 || $decode > min(count($hardware), $processes)
            || !is_int($staging) || $staging < 1 || !is_int($pipe) || $pipe < 0 || $pipe > intdiv($staging, count($threads))) {
            throw new \InvalidArgumentException('Invalid job or resource snapshot.');
        }
        $cpu = 0;
        foreach ($threads as $track => $count) {
            if (!is_int($count) || $count < 0 || $count > 64) throw new \InvalidArgumentException('Invalid thread count.');
            if (array_key_exists($track, $hardware)) {
                if ($count !== 1 || !is_string($hardware[$track]) || $hardware[$track] === '') {
                    throw new \InvalidArgumentException('Invalid hardware encoder.');
                }
            } else {
                $cpu += $count;
            }
        }
        $cost = ['jobs' => 1, 'encoderProcesses' => $processes, 'cpuSlots' => $cpu + $extraCpuSlots,
            'hardwareEncoders' => count($hardware), 'hardwareDecodeProcesses' => $decode,
            'memoryBytes' => $workingSetBytes + $pipe * count($threads), 'stagingBytes' => $staging];
        foreach ($cost as $key => $value) {
            if (!is_int($value) || $value > $this->limits[$key]) throw new \LengthException("Job exceeds $key budget.");
        }
        return $cost;
    }

    public function release(string $id): void
    {
        if (!isset($this->active[$id])) throw new \LogicException('Job is not active.');
        foreach ($this->active[$id] as $key => $value) $this->available[$key] += $value;
        unset($this->active[$id]);
    }

    public function available(): array { return $this->available; }
    public function limits(): array { return $this->limits; }
}
