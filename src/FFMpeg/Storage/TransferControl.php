<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Cooperative control. A blocking transport call remains bounded by its own timeout. */
final class TransferControl
{
    private int $started;
    private array $stageStarted = [];

    public function __construct(private ?\Closure $signal = null, private ?float $seconds = null,
        private ?\Closure $observe = null, private array $stageSeconds = [],
        private ?float $objectSeconds = null)
    {
        if ($seconds !== null && (!is_finite($seconds) || $seconds <= 0)) {
            throw new \InvalidArgumentException('Invalid transfer deadline.');
        }
        foreach ($objectSeconds === null ? $stageSeconds : [...$stageSeconds, $objectSeconds] as $limit) {
            if ((!is_int($limit) && !is_float($limit)) || !is_finite($limit) || $limit <= 0) {
                throw new \InvalidArgumentException('Invalid stage deadline.');
            }
        }
        $this->started = hrtime(true);
    }

    public function guard(string $stage): void
    {
        if ($this->seconds !== null && $this->elapsed() >= $this->seconds) {
            throw new UploadException('deadline', $stage);
        }
        $this->stageStarted[$stage] ??= hrtime(true);
        if (isset($this->stageSeconds[$stage]) && hrtime(true) - $this->stageStarted[$stage] >= $this->stageSeconds[$stage] * 1e9) {
            throw new UploadException('deadline', $stage);
        }
        $signal = $this->signal === null ? null : ($this->signal)($stage);
        if ($signal === 'paused' || $signal === 'cancelled') {
            throw new UploadException($signal, $stage);
        }
    }

    /** Start an independent object budget while retaining the parent deadline and signal. */
    public function forObject(): self
    {
        return new self(function (string $stage): void {
            $this->guard('asset_upload');
            $this->guard($stage);
        }, $this->objectSeconds, $this->observe, $this->stageSeconds);
    }

    public function elapsed(): float { return (hrtime(true) - $this->started) / 1e9; }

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
