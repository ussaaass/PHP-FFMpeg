<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

/** @internal Hold admission through inspection and removal of all staged files. */
final class BatchRunner
{
    public function __construct(private BenchmarkHost $host, private array $p, private Admission $budget) {}

    public function measure(array $settings, array $ids): array
    {
        $queued = $this->host->now();
        if (!$this->budget->acquire($settings['encoder'], $ids)) throw new \LogicException('Admission mismatch.');
        try {
            $batch = (new EncodeBatch($this->host, $this->p))->execute($settings, $ids, $queued);
            foreach ($batch['tasks'] as $id => &$task) {
                if ($task['error'] !== null) continue;
                $file = $this->host->path($id);
                $until = $task['start'] + $this->p['timeout'] * 1000000000;
                $stage = 'inspection';
                $task['checkStart'] = $this->host->now();
                try {
                    $task['media'] = $this->host->inspect($file, $settings['codec'], $until);
                    $task['checked'] = $this->host->now();
                    if ($this->p['quality']) {
                        $stage = 'quality';
                        $task['quality'] = $this->host->worker('quality', [$this->host->path('ref'), $file], $until);
                    }
                } catch (\Throwable $e) {
                    $task['error'] = $this->host->stopReason() ?? ($this->host->now() >= $until ? 'timeout' : $stage);
                }
                $task['finished'] = $this->host->now();
            }
            unset($task);
            return compact('queued') + $batch + ['closed' => $this->host->now(), 'stop' => $this->host->stopReason()];
        } finally {
            foreach ($ids as $id) $this->host->remove($id);
            $this->budget->release();
        }
    }
}
