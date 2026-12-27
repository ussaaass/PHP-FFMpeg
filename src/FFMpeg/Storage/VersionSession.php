<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** A fixed version; all reads operate on its immutable prefix and original receipts. */
final class VersionSession
{
    /** @internal */
    public function __construct(private ConditionalObjectStorage $storage, private string $bucket,
        private array $manifest, private array $reference)
    {
    }

    public function asset(): string { return $this->manifest['asset']; }
    public function version(): string { return $this->manifest['version']; }
    public function files(): array { return array_keys($this->manifest['files']); }
    public function entry(): string { return $this->manifest['entry']; }
    public function hasMediaCoverage(): bool { return $this->manifest['schema'] === 'f25-asset/2'; }

    /** Stream and verify the entire object. Consumers must discard output if this call throws. */
    public function read(string $path, \Closure $consume, ?TransferControl $control = null): void
    {
        [$target, $receipt, $entry] = $this->object($path);
        VerifiedRead::stream($this->storage, $target, $receipt, $entry['sha256'], $consume, $control);
    }

    public function range(string $path, ObjectRange $range, \Closure $consume, ?TransferControl $control = null): array
    {
        [$target, $receipt] = $this->object($path);
        return (new ObjectReader($this->storage))->read($target, $receipt, $range, $consume, $control);
    }

    /** @internal */
    public function reference(): array { return $this->reference; }

    /** @internal */
    public function assertCurrentObjects(?TransferControl $control = null, bool $readback = false): void
    {
        foreach ($this->files() as $path) {
            $control?->guard('asset_verify');
            [$target, $receipt] = $this->object($path);
            if ($readback) $this->read($path, static function (): void {}, $control);
            $control?->guard('asset_verify');
            $actual = $this->storage->head($target);
            $control?->guard('asset_verify');
            if (!$receipt->matches($actual)) throw new UploadException('conflict', 'asset_verify');
        }
    }

    private function object(string $path): array
    {
        $entry = $this->manifest['files'][$path] ?? null;
        if ($entry === null) throw new UploadException('missing_asset_path', 'read');
        return [new ObjectTarget($this->bucket, AssetPublisher::prefix($this->asset(), $this->version()).$path),
            VerifiedRead::receipt($entry['receipt']), $entry];
    }
}
