<?php

declare(strict_types=1);

namespace FFMpeg\Waveform;

use FFMpeg\Exception\InvalidArgumentException;

final class PeakOptions
{
    private function __construct(
        private int $resolution,
        private bool $perSecond,
        private ?int $streamIndex,
        private ?float $timeoutSeconds
    ) {
        if ($resolution < 1 || ($streamIndex !== null && $streamIndex < 0)
            || ($timeoutSeconds !== null && (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0))) {
            throw new InvalidArgumentException('Expected a positive waveform resolution and timeout, and a nonnegative stream index.');
        }
    }

    public static function perSecond(int $windows = 100, ?int $streamIndex = null, ?float $timeoutSeconds = null): self
    {
        return new self($windows, true, $streamIndex, $timeoutSeconds);
    }

    public static function frames(int $frames, ?int $streamIndex = null, ?float $timeoutSeconds = null): self
    {
        return new self($frames, false, $streamIndex, $timeoutSeconds);
    }

    public function streamIndex(): ?int
    {
        return $this->streamIndex;
    }

    public function timeoutSeconds(): ?float
    {
        return $this->timeoutSeconds;
    }

    /** @internal */
    public function windowRatio(int $sampleRate): array
    {
        if ($this->perSecond && $this->resolution > $sampleRate) {
            throw new InvalidArgumentException('Waveform windows per second must not exceed the sample rate.');
        }

        return $this->perSecond ? [$sampleRate, $this->resolution] : [$this->resolution, 1];
    }

    public function resolution(): array
    {
        return $this->perSecond ? ['windowsPerSecond' => $this->resolution] : ['framesPerWindow' => $this->resolution];
    }
}
