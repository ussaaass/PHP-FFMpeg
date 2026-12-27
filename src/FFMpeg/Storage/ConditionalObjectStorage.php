<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** The service must atomically enforce the condition and issue a distinct validator for each pointer commit. */
interface ConditionalObjectStorage extends RangeObjectStorage
{
    public function supportsPublication(): bool;

    /** Null means create only; otherwise update only if the supplied strong ETag still matches. */
    public function putPointer(ObjectTarget $target, string $content, string $commit, ?ObjectReceipt $previous): void;
}
