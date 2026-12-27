<?php

declare(strict_types=1);

namespace FFMpeg\Metadata;

final class MetadataReport implements \JsonSerializable
{
    /** @internal */
    public function __construct(private array $summary) {}

    public function verified(): bool
    {
        return $this->summary['status'] === 'published';
    }

    public function jsonSerialize(): array
    {
        return $this->summary;
    }
}
