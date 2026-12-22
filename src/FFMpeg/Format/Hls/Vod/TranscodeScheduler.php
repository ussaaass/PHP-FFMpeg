<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** Single-owner, non-blocking admission. The caller launches, monitors and reaps workers. */
final class TranscodeScheduler
{
    private array $waiting = [];
    private array $running = [];
    private int $ceiling;
    private int $limit;
    private bool $paused = false;
    private int $healthy = 0;

    /** Supply a dedicated idle budget. */
    public function __construct(private TranscodeBudget $budget, private int $maxQueued = 256,
        private int $maxWaitAdmissions = 8, private float $high = 0.9, private float $low = 0.7,
        private int $recoverySamples = 3)
    {
        if ($maxQueued < 1 || $maxWaitAdmissions < 1 || $recoverySamples < 1
            || !($low >= 0 && $low < $high && $high <= 1)) {
            throw new \InvalidArgumentException('Invalid scheduler settings.');
        }
        $this->limit = $this->ceiling = $budget->available()['jobs'];
        if ($this->limit !== $budget->limits()['jobs']) throw new \LogicException('Expected an idle budget.');
    }

    public function enqueue(string $id, array $resources, int $workingSetBytes, int $extraCpuSlots, int $priority = 0): void
    {
        if (isset($this->waiting[$id]) || isset($this->running[$id])) throw new \LogicException('Duplicate execution ID.');
        if (count($this->waiting) >= $this->maxQueued) throw new \OverflowException('Transcode queue full.');
        $this->budget->cost($id, $resources, $workingSetBytes, $extraCpuSlots);
        $this->waiting[$id] = ['age' => 0, 'priority' => $priority, 'request' => [$id, $resources, $workingSetBytes, $extraCpuSlots]];
    }

    /** Returns null when empty, throttled or waiting for capacity. */
    public function next(): ?TranscodeExecution
    {
        if (!$this->waiting || $this->paused || count($this->running) >= $this->limit) return null;
        $order = $this->waiting;
        $oldest = array_key_first($order);
        // Drain capacity for the oldest waiter after bounded successful admissions, including priority bypasses.
        if ($order[$oldest]['age'] >= $this->maxWaitAdmissions) {
            $order = [$oldest => $order[$oldest]];
        } else {
            uasort($order, static fn ($a, $b) => $b['priority'] <=> $a['priority']);
        }
        foreach ($order as $id => $job) {
            if (!$this->budget->tryAcquire(...$job['request'])) continue;
            unset($this->waiting[$id]);
            foreach ($this->waiting as $key => $other) {
                if ($other['age'] < $this->maxWaitAdmissions) ++$this->waiting[$key]['age'];
            }
            return $this->running[$id] = new TranscodeExecution($job['request'][0]);
        }
        return null;
    }

    /** Only remove queued work. Cancel running work through its execution handle. */
    public function cancelQueued(string $id): bool
    {
        if (!isset($this->waiting[$id])) return false;
        unset($this->waiting[$id]);
        return true;
    }

    /** Call after worker cleanup, including launch failures and cancellations. */
    public function finish(TranscodeExecution $execution): void
    {
        $id = $execution->id();
        if (($this->running[$id] ?? null) !== $execution) throw new \LogicException('Unknown or stale execution.');
        $this->budget->release($id);
        unset($this->running[$id]);
    }

    /** Only for synchronous workers that have fully stopped on return or throw. */
    public function runNext(callable $worker): bool
    {
        $execution = $this->next();
        if (!$execution) return false;
        try {
            $worker($execution);
            return true;
        } finally {
            $this->finish($execution);
        }
    }

    /** Caller-sampled utilization fractions. No running task is preempted. */
    public function feedback(float $cpu, float $memory): void
    {
        if (!($cpu >= 0 && $cpu <= 1 && $memory >= 0 && $memory <= 1)) {
            throw new \InvalidArgumentException('Expected utilization fractions.');
        }
        $pressure = max($cpu, $memory);
        if ($pressure >= $this->high) {
            if (!$this->paused) $this->limit = max(1, intdiv($this->limit, 2));
            $this->paused = true;
            $this->healthy = 0;
        } elseif ($pressure > $this->low) {
            $this->healthy = 0;
        } elseif (++$this->healthy >= $this->recoverySamples) {
            if ($this->paused) $this->paused = false;
            elseif ($this->limit < $this->ceiling) ++$this->limit;
            $this->healthy = 0;
        }
    }

    public function status(): array
    {
        return ['queued' => count($this->waiting), 'running' => count($this->running), 'paused' => $this->paused,
            'limit' => $this->limit, 'available' => $this->budget->available()];
    }
}
