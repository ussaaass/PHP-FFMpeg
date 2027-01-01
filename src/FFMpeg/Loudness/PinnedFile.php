<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

/** @internal Stable local directories only. A link pins identity, not content. */
final class PinnedFile
{
    private $handle;
    private array $identity;
    private ?string $pin = null;
    private string $digest;

    public function __construct(private Run $run, private string $path, bool $output = false)
    {
        $s = self::stat($path);
        if (!$s || ($s['mode'] & 0170000) !== 0100000 || $s['size'] < 1 || $s['nlink'] !== 1) $run->fail('file');
        $this->handle = @fopen($path, 'rb');
        if (!$this->handle) $run->fail('open');
        try {
            if ($output) {
                if (!@chmod($path, 0600)) $run->fail('permissions');
                $s['mode'] = 0100600;
                $pin = dirname($path).'/'.bin2hex(random_bytes(12));
                if (!@link($path, $pin)) $run->fail('pin');
                $this->pin = $pin;
                $s['nlink']++;
                $s['ctime'] = fstat($this->handle)['ctime'];
            }
            $this->identity = array_intersect_key($s, array_flip(['dev','ino','size','mode','nlink','mtime','ctime']));
            $this->digest = $this->hash();
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    private static function stat(string $path): array|false
    {
        clearstatcache(true, $path);
        return @lstat($path);
    }

    public function check(?string $target = null): void
    {
        $expected = $this->identity;
        $states = [fstat($this->handle), self::stat($this->path)];
        if ($this->pin) $states[] = self::stat($this->pin);
        if ($target !== null) {
            ++$expected['nlink'];
            unset($expected['ctime']);
            $states[] = self::stat($target);
        }
        foreach ($states as $s) if (!$s || array_diff_assoc($expected, $s)) $this->run->fail('identity');
    }

    private function hash(): string
    {
        $start = hrtime(true);
        $this->check();
        if (!rewind($this->handle)) $this->run->fail('seek');
        $hash = hash_init('sha256');
        for ($left = $this->identity['size']; $left > 0; $left -= strlen($chunk)) {
            $this->run->check();
            $chunk = fread($this->handle, min(1048576, $left));
            if ($chunk === false || $chunk === '') $this->run->fail('read');
            hash_update($hash, $chunk);
        }
        $this->check();
        $this->run->check();
        $digest = hash_final($hash);
        $this->run->digestSeconds += (hrtime(true)-$start)/1e9;
        return $digest;
    }

    public function verify(): void
    {
        if ($this->digest !== $this->hash()) $this->run->fail('digest');
    }

    public function publish(string $target): int
    {
        $this->verify();
        if (!$this->pin || !@link($this->pin, $target)) $this->run->fail('conflict');
        try {
            $this->check($target);
            return $this->identity['size'];
        } catch (\Throwable $e) {
            $s = self::stat($target);
            if ($s && $s['dev'] === $this->identity['dev'] && $s['ino'] === $this->identity['ino']) @unlink($target);
            throw $e;
        }
    }

    public function close(): void
    {
        if ($this->pin) @unlink($this->pin);
        if (is_resource($this->handle)) fclose($this->handle);
    }
}
