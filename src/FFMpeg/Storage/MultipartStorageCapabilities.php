<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Optional deployment capability for the strict multipart protocol. */
interface MultipartStorageCapabilities
{
    public function supportsMultipart(): bool;
}
