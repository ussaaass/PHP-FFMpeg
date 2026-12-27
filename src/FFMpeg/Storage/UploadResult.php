<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Receipt for one invocation and one object. Never a media publication result. */
final class UploadResult
{
    /** @internal */
    public function __construct(private UploadStatus $status, private array $metrics, private ?ObjectReceipt $receipt = null)
    {
    }

    public function receipt(): ?ObjectReceipt { return $this->receipt; }

    public function status(): UploadStatus { return $this->status; }

    /** Per invocation; submitted bytes are upper bounds when transport acknowledgements are missing. */
    public function metrics(): array { return $this->metrics; }
}
