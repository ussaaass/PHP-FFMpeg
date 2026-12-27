<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

final class ObjectTarget
{
    public function __construct(private string $bucket, private string $key)
    {
        if (!preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $bucket)
            || strlen($key) > 1024
            || !preg_match('~\A[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*\z~', $key)) {
            throw new \InvalidArgumentException('Invalid storage bucket or object key.');
        }
    }

    public function bucket(): string { return $this->bucket; }
    public function key(): string { return $this->key; }
}
