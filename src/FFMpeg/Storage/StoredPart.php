<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

final class StoredPart
{
    public function __construct(private int $number, private int $bytes, private string $etag, private ?string $sha256)
    {
        if ($number < 1 || $number > UploadOptions::MAX_PARTS || $bytes < 1 || !self::validTag($etag)
            || ($sha256 !== null && !preg_match('/\A[a-f0-9]{64}\z/', $sha256))) {
            throw new UploadException('invalid_response', 'part');
        }
    }

    /** @internal */
    public static function validTag(string $tag): bool
    {
        return (bool) preg_match('/\A"[\x21\x23-\x7e]{1,256}"\z/', $tag);
    }

    public function number(): int { return $this->number; }
    public function bytes(): int { return $this->bytes; }
    public function etag(): string { return $this->etag; }
    public function sha256(): ?string { return $this->sha256; }
}
