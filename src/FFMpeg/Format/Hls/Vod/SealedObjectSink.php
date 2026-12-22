<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** Bounded local staging adapter. submit() must consume the borrowed stream before returning. */
abstract class SealedObjectSink implements DeliverySink
{
    private array $files = [];
    private int $used = 0;
    private array $confirmed = [];

    public function __construct(private int $diskBudget)
    {
        if ($diskBudget < 1) {
            throw new \InvalidArgumentException('Expected a positive staging budget.');
        }
    }

    /** @param resource $stream @return array{lengthBytes:int,sha256:string} */
    abstract protected function submit(string $objectId, $stream): array;

    abstract protected function discard(): void;

    public function ready(string $objectId, int $length): bool { return true; }

    public function begin(string $objectId): void
    {
        $file = tmpfile();
        if (!$file) {
            throw new \RuntimeException('Cannot stage object.');
        }
        $this->files[$objectId] = $file;
    }

    public function write(string $objectId, int $offset, string $bytes): void
    {
        $file = $this->files[$objectId];
        $size = strlen($bytes);
        if ($size > $this->diskBudget - $this->used || ftell($file) !== $offset || fwrite($file, $bytes) !== $size) {
            throw new \RuntimeException('Staging budget exceeded or write failed.');
        }
        $this->used += $size;
    }

    public function seal(string $objectId): void
    {
        $file = $this->files[$objectId];
        $size = ftell($file);
        if ($size === false || !rewind($file)) {
            throw new \RuntimeException('Unable to rewind staged object.');
        }
        $this->confirmed[$objectId] = $this->submit($objectId, $file);
        fclose($file);
        unset($this->files[$objectId]);
        $this->used -= $size;
    }

    public function receipts(): array { return $this->confirmed; }

    public function abort(): void
    {
        foreach ($this->files as $file) {
            if (is_resource($file)) {
                fclose($file);
            }
        }
        $this->files = $this->confirmed = [];
        $this->used = 0;
        $this->discard();
    }
}
