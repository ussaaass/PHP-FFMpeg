<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Cooperative control. A blocking transport call remains bounded by its own timeout. */
final class TransferControl
{
    private int $started;
    private array $stageStarted = [];
    private ?self $parent = null;

    public function __construct(private ?\Closure $signal = null, private ?float $seconds = null,
        private ?\Closure $observe = null, private array $stageSeconds = [],
        private ?float $objectSeconds = null, private ?\Closure $clock = null)
    {
        if ($seconds !== null && (!is_finite($seconds) || $seconds <= 0)) {
            throw new \InvalidArgumentException('Invalid transfer deadline.');
        }
        $limits = array_values($stageSeconds);
        if ($objectSeconds !== null) $limits[] = $objectSeconds;
        foreach ($limits as $limit) {
            if ((!is_int($limit) && !is_float($limit)) || !is_finite($limit) || $limit <= 0) {
                throw new \InvalidArgumentException('Invalid stage deadline.');
            }
        }
        $this->started = $this->now();
    }

    public function guard(string $stage): void
    {
        $this->checkTime($stage);
        if ($this->parent !== null) {
            $this->parent->guard('asset_upload');
            if ($stage !== 'asset_upload') $this->parent->guard($stage);
        }
        $signal = $this->signal === null ? null : ($this->signal)($stage);
        $this->checkTime($stage);
        if ($signal === 'paused' || $signal === 'cancelled') {
            throw new UploadException($signal, $stage);
        }
    }

    /** Check elapsed time without allowing a late signal to override a reconciled write. */
    public function checkTime(string $stage): void
    {
        $now = $this->now();
        $this->stageStarted[$stage] ??= $now;
        if (($this->seconds !== null && $now - $this->started >= $this->seconds * 1e9)
            || (isset($this->stageSeconds[$stage]) && $now - $this->stageStarted[$stage] >= $this->stageSeconds[$stage] * 1e9)) {
            throw new UploadException('deadline', $stage);
        }
        if ($this->parent !== null) {
            $this->parent->checkTime($stage);
            if ($stage !== 'asset_upload') $this->parent->checkTime('asset_upload');
        }
    }

    private function now(): int { return $this->clock === null ? hrtime(true) : ($this->clock)(); }

    /** Start an independent object budget while retaining the parent deadline and signal. */
    public function forObject(): self
    {
        $child = new self(null, $this->objectSeconds, $this->observe, $this->stageSeconds, $this->objectSeconds, $this->clock);
        $child->parent = $this;
        return $child;
    }

    public function elapsed(): float { return ($this->now() - $this->started) / 1e9; }

    public function report(array $progress): void
    {
        if ($this->observe !== null) {
            try {
                ($this->observe)($progress + ['elapsedSeconds' => $this->elapsed(), 'etaSeconds' => null]);
            } catch (\Throwable $error) {
                throw new UploadException('observer_failed', 'progress');
            }
        }
    }
}
