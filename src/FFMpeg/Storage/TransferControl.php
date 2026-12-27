<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Cooperative control. A blocking transport call remains bounded by its own timeout. */
final class TransferControl
{
    private int $started;

    public function __construct(private ?\Closure $signal = null, private ?float $seconds = null,
        private ?\Closure $observe = null)
    {
        if ($seconds !== null && (!is_finite($seconds) || $seconds <= 0)) {
            throw new \InvalidArgumentException('Invalid transfer deadline.');
        }
        $this->started = hrtime(true);
    }

    public function guard(string $stage): void
    {
        if ($this->seconds !== null && $this->elapsed() >= $this->seconds) {
            throw new UploadException('deadline', $stage);
        }
        $signal = $this->signal === null ? null : ($this->signal)($stage);
        if ($signal === 'paused' || $signal === 'cancelled') {
            throw new UploadException($signal, $stage);
        }
    }

    public function elapsed(): float { return (hrtime(true) - $this->started) / 1e9; }

    public function report(array $progress): void
    {
        if ($this->observe !== null) {
            ($this->observe)($progress + ['elapsedSeconds' => $this->elapsed(), 'etaSeconds' => null]);
        }
    }
}
