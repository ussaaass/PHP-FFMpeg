<?php

declare(strict_types=1);

namespace FFMpeg\Metadata;

use FFMpeg\Exception\RuntimeException;

/** @internal Keep the inode alive and publish through a name never passed to a child. */
final class StagedOutput
{
    private $handle;
    private array $identity;
    private ?string $pin = null;

    public function __construct(private string $path)
    {
        $stat = self::stat($path);
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 || !$stat['size']) {
            throw new RuntimeException('Expected private regular output.');
        }
        $this->identity = array_intersect_key($stat, array_flip(['dev', 'ino', 'size']));
        $this->handle = @fopen($path, 'rb');
        $this->check();
        if (!@chmod($path, 0600)) {
            throw new RuntimeException('Cannot secure output.');
        }
    }

    private static function stat(string $path): array|false
    {
        clearstatcache(true, $path);

        return @lstat($path);
    }

    public function pin(): void
    {
        $name = dirname($this->path).'/.pin-'.bin2hex(random_bytes(16));
        if (!@link($this->path, $name)) {
            throw new RuntimeException('Cannot pin output.');
        }
        $this->pin = $name;
        $this->check();
    }

    public function check(?string $published = null): void
    {
        $paths = array_filter([$this->path, $this->pin, $published]);
        foreach ([fstat($this->handle), ...array_map([self::class, 'stat'], array_values($paths))] as $stat) {
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== count($paths)
                || array_intersect_key($stat, $this->identity) !== $this->identity) {
                throw new RuntimeException('Output identity changed.');
            }
        }
    }

    public function digest(MediaProcess $process): string
    {
        $this->check();
        if (!rewind($this->handle)) {
            throw new RuntimeException('Cannot rewind output.');
        }
        $hash = hash_init('sha256');
        $remaining = $this->identity['size'];
        while ($remaining > 0) {
            $process->check();
            $chunk = fread($this->handle, min($remaining, 1048576));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Incomplete output read.');
            }
            hash_update($hash, $chunk);
            $remaining -= strlen($chunk);
        }
        $this->check();

        return hash_final($hash);
    }

    public function publish(string $destination): int
    {
        $this->check();
        if (!$this->pin || !@link($this->pin, $destination)) {
            throw new RuntimeException('Publication conflict.');
        }
        try {
            $this->check($destination);
        } catch (\Throwable $failure) {
            $actual = self::stat($destination);
            if ($actual && $actual['dev'] === $this->identity['dev'] && $actual['ino'] === $this->identity['ino']) {
                @unlink($destination);
            }
            throw $failure;
        }

        return $this->identity['size'];
    }

    public function close(): void
    {
        if ($this->pin !== null) {
            @unlink($this->pin);
        }
        fclose($this->handle);
    }
}
