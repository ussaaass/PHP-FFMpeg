<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection;

final class KeyMaterial
{
    public function __construct(#[\SensitiveParameter] private string $masterKey)
    {
        if (strlen($masterKey) !== 32) {
            throw new \InvalidArgumentException('UMP master key must contain exactly 32 bytes.');
        }
    }

    public function bytes(): string { return $this->masterKey; }
    public function __debugInfo(): array { return ['masterKey' => '[redacted]']; }
    public function __serialize(): array { throw new \LogicException('Cannot serialize secret key material.'); }
}
