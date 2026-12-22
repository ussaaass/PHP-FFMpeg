<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** One admission. Object identity fences late completion callbacks after ID reuse. */
final class TranscodeExecution
{
    private bool $cancelled = false;

    /** @internal Created by TranscodeScheduler::next(). */
    public function __construct(private string $id) {}

    public function id(): string { return $this->id; }
    public function cancel(): void { $this->cancelled = true; }
    public function cancelled(): bool { return $this->cancelled; }
}
