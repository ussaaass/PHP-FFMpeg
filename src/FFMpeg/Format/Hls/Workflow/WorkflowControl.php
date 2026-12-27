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
    private array $credited = [];
    private int $samples = 0;
    private float $lastEmission = 0;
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

    private ?float $stageStart = null;

    public function __construct(private ?\Closure $observer = null, private ?\Closure $signal = null,
        private ?float $timeout = null, private ?float $renditionTimeout = null, private float $interval = 0.2,
        private ?float $stageTimeout = null)
    {
        if (!is_finite($interval) || $interval < 0) throw new \InvalidArgumentException('Invalid event interval.');
        foreach ([$timeout, $renditionTimeout, $stageTimeout] as $limit) {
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
        $this->stageStart = $this->start = self::now();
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
        if ($state['status'] === 'publishing') {
            $this->credited = array_fill_keys(array_keys($this->weights), true);
            $this->completed = $this->total;
        }
        $this->event($state);
    }

    /** @internal */
    public function event(array $state): void
    {
        $this->stageStart = $state['status'] === 'running' ? self::now() : null;
        $this->stage = $state['stage'];
        [$phase, $id] = array_pad(explode(':', $this->stage, 2), 2, null);
        $running = $state['status'] === 'running';
        if ($running && $phase === 'restore') {
            $this->trackStart = self::now();
            $this->fraction = 0;
            $this->buffer = '';
        }
        $this->track = $id;
        if ($phase !== 'encode' || !$running) {
            $this->speed = null;
            $this->samples = 0;
        }
        $this->context['reason'] = $state['reason'] ?? null;
        $this->context['revision'] = $state['revision'];
        $this->context['status'] = $state['status'];
        $this->context['reused'] = $state['reused'];
        if ($phase === 'validated' && $running && !isset($this->credited['v'.$id])) {
            $this->credited['v'.$id] = true;
            $this->completed += $this->weights['v'.$id];
            $this->fraction = 0;
            $this->trackStart = null;
        }
        $this->emit();
    }

    private function emit(): void
    {
        if (!$this->observer || $this->observerFailed) return;
        $weight = $this->weights['v'.$this->track] ?? 0;
        $work = $this->completed + $this->fraction * $weight;
        $done = $this->context['status'] === 'completed';
        $running = $this->context['status'] === 'running';
        $encoding = str_starts_with($this->stage, 'encode:');
        $validated = $this->track !== null && isset($this->credited['v'.$this->track]);
        $eta = null;
        $local = null;
        if ($running && $encoding && $this->samples >= 2 && $this->speed > 0 && $this->fraction < 1) {
            $local = (1 - $this->fraction) * $weight / $this->speed;
            $eta = ($this->total - $work) / $this->speed;
        }
        $percent = 100.0 * $this->fraction;
        $event = $this->context + ['sequence' => ++$this->sequence, 'stage' => $this->stage, 'rendition' => $this->track,
            'elapsedSeconds' => self::now() - $this->start, 'percent' => $done ? 100.0 : min(99.9, 100 * $work / $this->total),
            'renditionPercent' => $validated ? 100.0 : ($encoding ? $percent : null),
            'stagePercent' => $done || $validated ? 100.0 : ($encoding ? $percent : null),
            'renditionEtaSeconds' => $local, 'stageEtaSeconds' => $local,
            'etaScope' => $eta === null ? null : 'remaining_encoding_at_current_pixel_rate',
            'etaSeconds' => $done ? 0.0 : $eta];
        try {
            ($this->observer)($event);
        } catch (\Throwable $error) {
            $this->observerFailed = true;
        }
    }

    /** @internal Parse only the machine-readable stdout stream. */
    public function progress(string $chunk, float $duration): void
    {
        if (($this->context['status'] ?? null) !== 'running' || $this->track === null || $duration <= 0 || !is_finite($duration)) return;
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
                ++$this->samples;
                $this->lastTime = $now;
                $this->lastWork = $work;
            }
            if ($now - $this->lastEmission >= $this->interval || $next === 1.0) {
                $this->lastEmission = $now;
                $this->emit();
            }
        }
        if (strlen($this->buffer) > 4096) $this->buffer = '';
    }

    /** @internal */
    public function guard(bool $boundary = false): void
    {
        if ($this->signal && $this->request !== 'cancel') {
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
        $earliest = INF;
        foreach (['timeout' => [$this->start, $this->timeout],
                  'rendition_timeout' => [$this->trackStart, $this->renditionTimeout],
                  'stage_timeout' => [$this->stageStart, $this->stageTimeout]] as $reason => [$start, $limit]) {
            if ($start !== null && $limit !== null && $start + $limit <= $now && $start + $limit < $earliest) {
                $earliest = $start + $limit;
                $this->request = $reason;
            }
        }
        if ($this->request && ($boundary || $this->request !== 'pause')) {
            $this->stopReason ??= $this->request;
            throw new \RuntimeException($this->context ? 'Workflow control requested a stop.' : 'Workflow admission stopped: '.$this->outcome().'.');
        }
    }

    /** @internal */
    public function reason(): ?string { return $this->stopReason; }

    /** @internal */
    public function outcome(): ?string
    {
        return ['pause' => 'paused', 'cancel' => 'cancelled', 'timeout' => 'timed_out', 'stage_timeout' => 'timed_out', 'rendition_timeout' => 'timed_out', 'signal_failed' => 'failed'][$this->stopReason ?? ''] ?? null;
    }

    /** @internal */
    public function run(Process $process, ?float $duration = null): void
    {
        $this->supervise($process, $duration, null);
    }

    /** @internal Stream probe records without retaining Symfony's output buffers. */
    public function stream(Process $process, \Closure $consume): void
    {
        $process->disableOutput();
        $this->supervise($process, null, $consume);
    }

    /** @internal Deadline for a read-only check before resuming an existing publication. */
    public function checkPublication(\Closure $check): void
    {
        $this->stageStart = self::now();
        try {
            $this->guard(true);
            $check();
            $this->guard(true);
        } finally {
            $this->stageStart = null;
        }
    }

    private function supervise(Process $process, ?float $duration, ?\Closure $consume): void
    {
        $this->guard();
        $process->setTimeout(null);
        if ($duration !== null) {
            $this->lastTime = self::now();
            $this->lastWork = 0;
            $this->lastEmission = 0;
            $process->disableOutput();
        }
        try {
            $process->start($duration === null ? $consume : function ($type, $data) use ($duration) {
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
