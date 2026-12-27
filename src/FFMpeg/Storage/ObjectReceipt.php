<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

final class ObjectReceipt
{
    public function __construct(private int $bytes, private string $etag, private ?string $version, private ?string $marker)
    {
        if ($bytes < 0 || !StoredPart::validTag($etag) || !self::validVersion($version)) {
            throw new UploadException('invalid_response', 'verify');
        }
    }

    /** @internal */
    public static function validVersion(?string $version): bool
    {
        return $version === null || (bool) preg_match('/\A[\x21-\x7e]{1,1024}\z/', $version);
    }

    /** Compare the exact values of a remote snapshot; version IDs are opaque. */
    public function matches(?self $other): bool
    {
        return $other !== null && $this->bytes === $other->bytes && $this->etag === $other->etag
            && $this->version === $other->version && $this->marker === $other->marker;
    }

    public function bytes(): int { return $this->bytes; }
    public function etag(): string { return $this->etag; }
    public function version(): ?string { return $this->version; }
    public function marker(): ?string { return $this->marker; }
}
