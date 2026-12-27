<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

final class UploadOptions
{
    public const MIN_PART = 5242880;
    public const MAX_BUFFER = 67108864;
    public const MAX_PARTS = 10000;

    public function __construct(private int $multipartThreshold = 16777216, private int $partBytes = 8388608,
        private int $maxRetries = 2, private int $maxObjectBytes = 68719476736)
    {
        if (PHP_INT_SIZE !== 8 || $multipartThreshold < 1 || $multipartThreshold > self::MAX_BUFFER
            || $partBytes < self::MIN_PART || $partBytes > self::MAX_BUFFER || $maxRetries < 0 || $maxRetries > 5
            || $maxObjectBytes < 1 || $maxObjectBytes > self::MAX_BUFFER * self::MAX_PARTS) {
            throw new \InvalidArgumentException('Invalid upload budget or unsupported PHP integer size.');
        }
    }

    public function maxRetries(): int { return $this->maxRetries; }
    public function maxObjectBytes(): int { return $this->maxObjectBytes; }

    /** @internal */
    public function plan(int $bytes): array
    {
        $multipart = $bytes >= $this->multipartThreshold;
        $count = $multipart ? intdiv($bytes - 1, $this->partBytes) + 1 : 1;
        if ($bytes < 0 || $bytes > $this->maxObjectBytes || $count > self::MAX_PARTS) {
            throw new UploadException('budget', 'source');
        }
        return ['bytes' => $bytes, 'threshold' => $this->multipartThreshold, 'partBytes' => $this->partBytes,
            'count' => $count, 'mode' => $multipart ? 'multipart' : 'put', 'integrity' => 'sha256-readback'];
    }
}
