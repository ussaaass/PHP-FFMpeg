<?php

declare(strict_types=1);

namespace FFMpeg\Clipping;

final class ClipResult implements \JsonSerializable
{
    /** @internal */
    public function __construct(private array $report) {}
    public function verified(): bool { return $this->report['verified']; }
    public function jsonSerialize(): array { return $this->report; }
}
