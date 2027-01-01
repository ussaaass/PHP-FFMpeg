<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

final class LoudnessException extends \FFMpeg\Exception\RuntimeException
{
    public function __construct(private string $phase, private string $reason, private array $tracks = [])
    {
        parent::__construct("Loudness failed: $phase ($reason).");
    }

    public function stage(): string { return $this->phase; }
    public function reason(): string { return $this->reason; }
    public function tracks(): array { return $this->tracks; }
}
