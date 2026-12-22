<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection;

final class UnitContext implements \JsonSerializable
{
    public function __construct(
        private string $releaseId,
        private string $trackId,
        private string $kind,
        private ?int $sequence,
        private string $objectId,
        private int $offset,
        private int $length
    ) {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $releaseId)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $trackId)
            || !in_array($kind, ['init', 'media'], true)
            || ($kind === 'init' && $sequence !== null)
            || ($kind === 'media' && (!is_int($sequence) || $sequence < 0 || $sequence > 9007199254740991))
            || !preg_match('~^[A-Za-z0-9][A-Za-z0-9._:/-]{0,319}$~D', $objectId)
            || $offset < 0 || $length < 1 || $offset > 9007199254740991 - $length) {
            throw new \InvalidArgumentException('Invalid UMP unit context.');
        }
    }

    public function jsonSerialize(): array
    {
        return ['release' => $this->releaseId, 'track' => $this->trackId, 'kind' => $this->kind,
            'sequence' => $this->sequence, 'object' => $this->objectId, 'offset' => $this->offset, 'length' => $this->length];
    }

    public function releaseId(): string { return $this->releaseId; }
    public function sequence(): ?int { return $this->sequence; }
}
