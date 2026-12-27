<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Private local journal for one publication. The permanent lock precedes all child upload locks. */
final class PublicationCheckpoint
{
    private string $base;
    private bool $locked = false;

    public function __construct(string $directory, string $job, private string $key)
    {
        $real = realpath($directory);
        if ($real === false || is_link(rtrim($directory, '/')) || strlen($key) < 32 || !AssetManifest::validId($job)) {
            throw new UploadException('invalid_checkpoint', 'publish');
        }
        $this->base = $real.'/publication-'.$job;
        $this->checkDirectory();
    }

    public function __serialize(): array { throw new \LogicException('Publication checkpoints cannot be serialized.'); }
    public function __debugInfo(): array { return []; }

    /** @internal */
    public function child(string $binding, string $path): UploadCheckpoint
    {
        if (!$this->locked) throw new \LogicException('Publication lock required.');
        $id = hash('sha256', basename($this->base)."\0".$binding."\0".$path);
        return new UploadCheckpoint(dirname($this->base), 'asset-'.$id, $this->key);
    }

    /** @internal */
    public function locked(\Closure $run): array
    {
        $this->checkDirectory();
        $path = $this->base.'.lock';
        $lock = @fopen($path, 'xb');
        if (is_resource($lock) && !@chmod($path, 0600)) {
            fclose($lock);
            throw new UploadException('checkpoint_io', 'publish');
        }
        $lock = $lock ?: $this->open($path);
        if (!is_resource($lock)) throw new UploadException('checkpoint_io', 'publish');
        try {
            if ($this->locked || !flock($lock, LOCK_EX | LOCK_NB)) throw new UploadException('busy', 'publish');
            $this->locked = true;
            try {
                return $run($this->load());
            } finally {
                $this->locked = false;
            }
        } finally {
            fclose($lock);
        }
    }

    public function status(): string { return $this->load()['status'] ?? 'new'; }

    private function load(): ?array
    {
        $this->checkDirectory();
        $file = $this->open($this->base.'.json');
        if ($file === null) return null;
        try {
            $text = stream_get_contents($file, 32769);
        } finally {
            fclose($file);
        }
        if (!is_string($text) || strlen($text) > 32768 || ($text[64] ?? '') !== "\n") {
            throw new UploadException('invalid_checkpoint', 'publish');
        }
        $json = substr($text, 65);
        $state = json_decode($json, true, 16);
        $schema = $state['schema'] ?? null;
        if (!in_array($schema, ['f25-publication/1', 'f25-publication/2'], true)
            || !hash_equals(substr($text, 0, 64), $this->mac($json, $schema))) {
            throw new UploadException('invalid_checkpoint', 'publish');
        }
        return $state;
    }

    /** @internal */
    public function save(array $state): void
    {
        if (!$this->locked) throw new \LogicException('Publication lock required.');
        $this->checkDirectory();
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $text = $this->mac($json, 'f25-publication/2')."\n".$json;
        $path = $this->base.'.tmp-'.bin2hex(random_bytes(12));
        $file = strlen($text) <= 32768 ? @fopen($path, 'xb') : false;
        if (!$file) throw new UploadException('checkpoint_io', 'publish');
        try {
            if (!@chmod($path, 0600) || @fwrite($file, $text) !== strlen($text) || !@fflush($file)
                || !@rename($path, $this->base.'.json')) throw new UploadException('checkpoint_io', 'publish');
        } finally {
            fclose($file);
            if (file_exists($path)) @unlink($path);
        }
    }

    private function mac(string $json, string $schema): string
    {
        return hash_hmac('sha256', 'php-ffmpeg:'.$schema."\0".basename($this->base)."\0".$json, $this->key);
    }

    private function checkDirectory(): void
    {
        $directory = dirname($this->base);
        clearstatcache(true, $directory);
        $stat = @lstat($directory);
        if ($stat === false || ($stat['mode'] & 0170077) !== 0040000
            || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid())) {
            throw new UploadException('invalid_checkpoint', 'publish');
        }
    }

    private function open(string $path)
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) return null;
        if (($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1
            || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid())) {
            throw new UploadException('invalid_checkpoint', 'publish');
        }
        $file = @fopen($path, 'rb');
        $opened = $file ? fstat($file) : false;
        if ($opened === false || $opened['ino'] !== $stat['ino'] || $opened['dev'] !== $stat['dev']) {
            if ($file) fclose($file);
            throw new UploadException('checkpoint_io', 'publish');
        }
        return $file;
    }
}
