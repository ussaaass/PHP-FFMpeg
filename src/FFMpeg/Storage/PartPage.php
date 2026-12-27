<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

final class PartPage
{
    /** @param list<StoredPart> $parts */
    public function __construct(private array $parts, private ?int $next)
    {
        if (count($parts) > 1000) {
            throw new UploadException('invalid_response', 'list');
        }
    }

    public function parts(): array { return $this->parts; }
    public function next(): ?int { return $this->next; }
}
