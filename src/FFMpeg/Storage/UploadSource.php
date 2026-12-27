<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** @internal One opened, caller-owned, finished local file. */
final class UploadSource
{
    private const CHUNK = 65536;
    private $stream;
    private array $stat;

    public function __construct(private string $path, private ?TransferControl $control = null)
    {
        clearstatcache(true, $path);
        $info = $path !== '' && !str_contains($path, "\0") && !str_contains($path, '://') ? @lstat($path) : false;
        if ($info === false || ($info['mode'] & 0170000) !== 0100000) {
            throw new UploadException('invalid_source', 'source');
        }
        $this->stream = @fopen($path, 'rb');
        if (!is_resource($this->stream)) {
            throw new UploadException('invalid_source', 'source');
        }
        $this->stat = $info;
        $this->check();
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    public function bytes(): int { return $this->stat['size']; }

    public function scan(array $plan): array
    {
        $this->seek(0);
        $whole = hash_init('sha256');
        $parts = [];
        for ($number = 1; $number <= $plan['count']; ++$number) {
            $parts[$number] = $this->copy(self::partLength($plan, $number), static function (string $chunk) use ($whole): void {
                hash_update($whole, $chunk);
            });
        }
        $this->check();
        return [hash_final($whole), $parts];
    }

    public static function partLength(array $plan, int $number): int
    {
        return $plan['mode'] === 'put' ? $plan['bytes'] : min($plan['partBytes'], $plan['bytes'] - ($number - 1) * $plan['partBytes']);
    }

    /** @return resource Seekable bounded spool containing precisely the hashed bytes. */
    public function body(int $offset, int $bytes, string $expected)
    {
        $this->seek($offset);
        $body = @tmpfile();
        if (!is_resource($body)) {
            throw new UploadException('spool_io', 'source');
        }
        try {
            $digest = $this->copy($bytes, static function (string $chunk) use ($body): void {
                if (@fwrite($body, $chunk) !== strlen($chunk)) {
                    throw new UploadException('spool_io', 'source');
                }
            });
            $this->check();
            if ($digest !== $expected) {
                throw new UploadException('source_changed', 'source');
            }
            if (!@fflush($body) || !rewind($body)) {
                throw new UploadException('spool_io', 'source');
            }
            $this->control?->guard('source');
            return $body;
        } catch (\Throwable $error) {
            fclose($body);
            throw $error;
        }
    }

    private function seek(int $offset): void
    {
        $this->check();
        if (fseek($this->stream, $offset) !== 0) {
            throw new UploadException('source_io', 'source');
        }
    }

    private function copy(int $remaining, \Closure $consume): string
    {
        $hash = hash_init('sha256');
        while ($remaining > 0) {
            $this->control?->guard('source');
            $data = @fread($this->stream, min($remaining, self::CHUNK));
            if ($data === false || $data === '') {
                throw new UploadException('source_changed', 'source');
            }
            $consume($data);
            hash_update($hash, $data);
            $remaining -= strlen($data);
        }
        return hash_final($hash);
    }

    private function check(): void
    {
        clearstatcache(true, $this->path);
        $path = @lstat($this->path);
        $open = fstat($this->stream);
        foreach (['dev', 'ino', 'size', 'mode', 'mtime', 'ctime'] as $field) {
            if (($path[$field] ?? null) !== $this->stat[$field] || ($open[$field] ?? null) !== $this->stat[$field]) {
                throw new UploadException('source_changed', 'source');
            }
        }
    }
}
