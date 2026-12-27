<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Workflow;

use Symfony\Component\Process\Process;

/** One attempt. The optional signal reader returns null, pause or cancel. */
final class WorkflowControl
{
    private ?float $start = null;
    private ?float $trackStart = null;
    private ?string $track = null;
    private ?string $request = null;
    private ?string $stopReason = null;
    private array $weights = [];
    private float $total = 0;
    private float $completed = 0;
    private float $fraction = 0;
    private float $lastTime = 0;
    private float $lastWork = 0;
    private ?float $speed = null;
    private int $sequence = 0;
    private array $context = [];
    private bool $observerFailed = false;
    private string $stage = 'verify';
    private string $buffer = '';

    public function __construct(private ?\Closure $observer = null, private ?\Closure $signal = null,
        private ?float $timeout = null, private ?float $renditionTimeout = null)
    {
        foreach ([$timeout, $renditionTimeout] as $limit) {
            if ($limit !== null && (!is_finite($limit) || $limit <= 0)) {
                throw new \InvalidArgumentException('Deadlines must be finite positive seconds.');
            }
        }
    }

    public function pause(): void { $this->request ??= 'pause'; }
    public function cancel(): void { $this->request = 'cancel'; }

    private static function now(): float { return hrtime(true) / 1e9; }

    /** @internal */
    public function start(): void
    {
        WorkflowCheckpoint::check($this->start === null);
        $this->start = self::now();
    }

    /** @internal */
    public function bind(array $state, float $duration): void
    {
        $this->context = array_intersect_key($state, array_flip(['job', 'run', 'attempt']));
        foreach ($state['identity']['tracks'] as [$id, $width, $height]) {
            $this->weights['v'.$id] = $width * $height * $duration;
        }
        $this->total = array_sum($this->weights);
        WorkflowCheckpoint::check($this->total > 0 && is_finite($this->total));
        $this->lastTime = self::now();
        $this->event($state);
    }

    /** @internal */
    public function event(array $state): void
    {
        $this->stage = $state['stage'];
        [$phase, $id] = array_pad(explode(':', $this->stage, 2), 2, null);
        if ($phase === 'restore') {
            $this->track = $id;
            $this->trackStart = self::now();
            $this->fraction = 0;
            $this->buffer = '';
        }
        $this->context['reason'] = $state['reason'] ?? null;
        $this->context['revision'] = $state['revision'];
        $this->context['status'] = $state['status'];
        $this->context['reused'] = $state['reused'];
        if ($phase === 'validated' && $state['status'] === 'running') {
            $this->completed += $this->weights['v'.$id];
            $this->fraction = 0;
            $this->trackStart = null;
        }
        $this->emit();
        if ($phase === 'validated') $this->track = null;
    }

    private function emit(): void
    {
        if (!$this->observer || $this->observerFailed) return;
        $work = $this->completed + $this->fraction * ($this->weights['v'.$this->track] ?? 0);
        $done = $this->context['status'] === 'completed';
        $event = $this->context + ['sequence' => ++$this->sequence, 'stage' => $this->stage, 'rendition' => $this->track,
            'elapsedSeconds' => self::now() - $this->start, 'percent' => $done ? 100.0 : min(99.9, 100 * $work / $this->total),
            'etaSeconds' => $done ? 0.0 : ($this->speed && $work < $this->total ? ($this->total - $work) / $this->speed : null)];
        try {
            ($this->observer)($event);
        } catch (\Throwable $error) {
            $this->observerFailed = true;
        }
    }

    /** @internal Parse only the machine-readable stdout stream. */
    public function progress(string $chunk, float $duration): void
    {
        $this->buffer .= $chunk;
        while (($end = strpos($this->buffer, "\n")) !== false) {
            $line = rtrim(substr($this->buffer, 0, $end), "\r");
            $this->buffer = substr($this->buffer, $end + 1);
            if (!preg_match('/^out_time_us=(\d{1,16})$/D', $line, $match)) continue;
            $next = min(1.0, (float) $match[1] / 1000000 / $duration);
            if ($next <= $this->fraction) continue;
            $this->fraction = $next;
            $now = self::now();
            $work = $next * $this->weights['v'.$this->track];
            if ($now - $this->lastTime >= 0.2) {
                $rate = ($work - $this->lastWork) / ($now - $this->lastTime);
                $this->speed = $this->speed === null ? $rate : 0.75 * $this->speed + 0.25 * $rate;
                $this->lastTime = $now;
                $this->lastWork = $work;
            }
            $this->emit();
        }
        if (strlen($this->buffer) > 4096) $this->buffer = '';
    }

    /** @internal */
    public function guard(bool $boundary = false): void
    {
        if (!$this->context) {
            if ($this->timeout !== null && self::now() - $this->start >= $this->timeout) {
                throw new \RuntimeException('Workflow admission deadline exceeded.');
            }
            return;
        }
        if ($this->signal) {
            try {
                $value = ($this->signal)();
                if ($value === 'cancel') $this->cancel();
                elseif ($value === 'pause') $this->pause();
                elseif ($value !== null) $this->request = 'signal_failed';
            } catch (\Throwable $error) {
                $this->request = 'signal_failed';
            }
        }
        $now = self::now();
        if ($this->timeout !== null && $now - $this->start >= $this->timeout) $this->request = 'timeout';
        if ($this->trackStart !== null && $this->renditionTimeout !== null && $now - $this->trackStart >= $this->renditionTimeout) $this->request = 'rendition_timeout';
        if ($this->request && ($boundary || $this->request !== 'pause')) {
            $this->stopReason ??= $this->request;
            throw new \RuntimeException('Workflow control requested a stop.');
        }
    }

    /** @internal */
    public function reason(): ?string { return $this->stopReason; }

    /** @internal */
    public function outcome(): ?string
    {
        return ['pause' => 'paused', 'cancel' => 'cancelled', 'timeout' => 'timed_out', 'rendition_timeout' => 'timed_out', 'signal_failed' => 'failed'][$this->stopReason ?? ''] ?? null;
    }

    /** @internal */
    public function run(Process $process, ?float $duration = null): void
    {
        $this->guard();
        $process->setTimeout(null);
        if ($duration !== null) {
            $this->lastTime = self::now();
            $this->lastWork = 0;
            $process->disableOutput();
        }
        try {
            $process->start($duration === null ? null : function ($type, $data) use ($duration) {
                if ($type === Process::OUT) $this->progress($data, $duration);
            });
            while ($process->isRunning()) {
                $this->guard();
                usleep(25000);
            }
            $this->guard();
        } finally {
            if ($process->isRunning()) $process->stop(0.5);
        }
    }
}
