<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

final class UploadException extends \RuntimeException
{
    private array $metrics = [];

    public function __construct(private string $reason, private string $stage, private bool $retryable = false,
        private ?array $diagnosis = null)
    {
        parent::__construct('Object upload: '.$reason.' ('.$stage.').');
    }

    public function reason(): string { return $this->reason; }
    public function stage(): string { return $this->stage; }
    public function retryable(): bool { return $this->retryable; }
    public function metrics(): array { return $this->metrics; }
    public function diagnosis(): ?array { return $this->diagnosis; }

    /** @internal */
    public function withMetrics(array $metrics): self
    {
        $this->metrics = $metrics;
        return $this;
    }
}
