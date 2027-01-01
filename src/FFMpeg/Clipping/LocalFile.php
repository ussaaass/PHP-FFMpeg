<?php

declare(strict_types=1);

namespace FFMpeg\Clipping;

/** @internal Keep the inode open until publication or cleanup. */
final class LocalFile
{
    private $handle;
    private array $identity;
    private string $digest;
    private ?string $pin = null;

    public static function path(Execution $run, string $name): string
    {
        if ($name === '' || preg_match('~[\x00-\x1f]|^[a-z][a-z0-9+.-]*:|/$~i', $name)) $run->fail('path');
        $dir = realpath(dirname($name));
        if (!$dir || !is_dir($dir) || in_array(basename($name),['.','..'],true)) $run->fail('path');
        $path = $dir.'/'.basename($name);
        clearstatcache(true);
        if (is_link($path)) $run->fail('alias');

        return $path;
    }

    public function __construct(private Execution $run, private string $path, bool $candidate = false)
    {
        clearstatcache(true);
        if (!is_file($path) || is_link($path) || !($this->handle = @fopen($path,'rb'))) $run->fail('file');
        $s = fstat($this->handle);
        if (!$s || $s['nlink'] !== 1 || !$s['size']) $run->fail('identity');
        $this->identity = array_intersect_key($s, array_flip(['dev','ino','size','mtime','mode']));
        if ($candidate) {
            if (!@chmod($path,0600)) $run->fail('permissions');
            $this->identity['mode'] = 0100600;
            if (!@link($path, $path.'.pin')) $run->fail('pin');
            $this->pin = $path.'.pin';
        }
        $this->digest = $this->hash();
    }

    private function hash(): string
    {
        $start = hrtime(true);
        if (!rewind($this->handle)) $this->run->fail('read');
        $ctx = hash_init('sha256');
        for ($left = $this->identity['size']; $left > 0; $left -= $n) {
            $this->run->check();
            $n = hash_update_stream($ctx,$this->handle,min(262144,$left));
            if (!$n) $this->run->fail('read');
        }
        $this->run->report['digestSeconds'] += (hrtime(true)-$start)/1e9;

        return hash_final($ctx);
    }

    public function verify(?string $target = null): void
    {
        $names = array_filter([$this->path,$this->pin,$target]);
        clearstatcache(true);
        foreach ($names as $name) {
            $s = @lstat($name);
            if (!$s || $s['nlink']!==count($names) || array_diff_assoc($this->identity,$s)) $this->run->fail('identity');
        }
        if ($this->digest !== $this->hash()) $this->run->fail('digest');
        $this->run->check();
    }

    public function publish(string $target): int
    {
        $this->verify();
        if (!$this->pin || !@link($this->pin,$target)) $this->run->fail('conflict');
        try { $this->verify($target); }
        catch (\Throwable $error) {
            $this->remove($target);
            throw $error;
        }

        return $this->identity['size'];
    }

    private function remove(string $name): void
    {
        clearstatcache(true);
        $s = @lstat($name);
        if ($s && $s['dev']===$this->identity['dev'] && $s['ino']===$this->identity['ino']) @unlink($name);
    }

    public function close(): void
    {
        if ($this->pin) {
            $this->remove($this->pin);
            $this->remove($this->path);
        }
        fclose($this->handle);
    }
}
