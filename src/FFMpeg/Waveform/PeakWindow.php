<?php

declare(strict_types=1);

namespace FFMpeg\Waveform;

final class PeakWindow implements \JsonSerializable
{
    /** @internal */
    public function __construct(
        private int $index,
        private int $startFrame,
        private int $frameCount,
        private int $sampleRate,
        private array $min,
        private array $max
    ) {
    }

    public function index(): int
    {
        return $this->index;
    }

    public function startFrame(): int
    {
        return $this->startFrame;
    }

    public function frameCount(): int
    {
        return $this->frameCount;
    }

    public function startSeconds(): float
    {
        return $this->startFrame / $this->sampleRate;
    }

    public function endSeconds(): float
    {
        return ($this->startFrame + $this->frameCount) / $this->sampleRate;
    }

    /** @return list<float> In decoded channel order */
    public function min(): array
    {
        return $this->min;
    }

    /** @return list<float> In decoded channel order */
    public function max(): array
    {
        return $this->max;
    }

    public function jsonSerialize(): array
    {
        return [
            'index' => $this->index(), 'startFrame' => $this->startFrame(), 'frameCount' => $this->frameCount(),
            'startSeconds' => $this->startSeconds(), 'endSeconds' => $this->endSeconds(),
            'min' => $this->min(), 'max' => $this->max(),
        ];
    }
}
