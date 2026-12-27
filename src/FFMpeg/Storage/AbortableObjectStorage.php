<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Optional capability. The caller exclusively owns the exact upload ID. */
interface AbortableObjectStorage extends ObjectStorage
{
    public function abortMultipart(ObjectTarget $target, string $uploadId): void;
}
