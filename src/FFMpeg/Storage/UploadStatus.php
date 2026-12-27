<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

final class UploadStatus
{
    /** @internal */
    public function __construct(private string $state, private int $attempt, private int $revision, private array $parts,
        private ?array $object)
    {
    }

    public function state(): string { return $this->state; }
    public function attempt(): int { return $this->attempt; }
    public function revision(): int { return $this->revision; }
    /** Confirmed part numbers at the last durable revision; resume reconciles them again. */
    public function confirmedParts(): array { return $this->parts; }
    /** @return array{bytes:int,sha256:string,etag:string,version:?string}|null */
    public function verifiedObject(): ?array { return $this->object; }
}
