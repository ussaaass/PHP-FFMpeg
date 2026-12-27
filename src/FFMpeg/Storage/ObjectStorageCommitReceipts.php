<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Optional transport capability. These methods have the same conditional-write contract as ObjectStorage. */
interface ObjectStorageCommitReceipts extends ObjectStorage
{
    /** @param list<StoredPart> $parts Ascending, exact completion list. */
    public function completeWithReceipt(ObjectTarget $target, string $uploadId, array $parts): CommitReceipt;

    /** @param resource $body Seekable exact object, positioned at zero; caller owns it. */
    public function putWithReceipt(ObjectTarget $target, $body, int $bytes, string $sha256, string $marker): CommitReceipt;
}
