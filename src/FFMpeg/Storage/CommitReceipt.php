<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Identity fields supplied by a successful submission. Null version means no version was supplied. */
final class CommitReceipt
{
    public function __construct(private string $etag, private ?string $version)
    {
        if (!StoredPart::validTag($etag) || !ObjectReceipt::validVersion($version)) {
            throw new UploadException('invalid_commit_identity', 'commit');
        }
    }

    public function etag(): string { return $this->etag; }
    public function version(): ?string { return $this->version; }
}
