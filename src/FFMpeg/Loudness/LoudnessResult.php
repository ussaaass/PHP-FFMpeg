<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

final class LoudnessResult implements \JsonSerializable
{
    /** @internal */
    public function __construct(private array $tracks, private string $status, private array $times, private int $bytes,
        private float $digestSeconds = 0, private int $processes = 0) {}

    public function verified(): bool { return $this->status === 'published'; }
    public function status(): string { return $this->status; }
    public function tracks(): array { return $this->tracks; }
    public function inputMeasurement(?int $index = null): Measurement
    {
        $track = $this->tracks[$index ?? array_key_first($this->tracks)];
        return isset($track['inputReference']) ? $track['input']->withReference($track['inputReference']) : $track['input'];
    }

    public function outputMeasurement(?int $index = null): ?Measurement
    {
        $track = $this->tracks[$index ?? array_key_first($this->tracks)] ?? [];
        return isset($track['encodedReference']) ? $track['encoded']->withReference($track['encodedReference']) : ($track['encoded'] ?? null);
    }
    public function jsonSerialize(): array
    {
        return ['schema'=>1, 'status'=>$this->status, 'verified'=>$this->verified(), 'tracks'=>array_values($this->tracks),
            'stageDurations'=>$this->times, 'outputBytes'=>$this->bytes,'digestSeconds'=>$this->digestSeconds,'processes'=>$this->processes];
    }
}
