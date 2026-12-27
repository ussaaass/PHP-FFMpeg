<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** One task in an existing private, trusted local POSIX directory. */
final class UploadCheckpoint
{
    private const MAX_STATE = 4194304;
    private string $directory;
    private string $path;
    private bool $locked = false;

    public function __construct(string $directory, private string $job, private string $key)
    {
        $directory = rtrim($directory, '/');
        $real = realpath($directory);
        if (strlen($key) < 32 || !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $job)
            || $real === false || is_link($directory)) {
            throw new UploadException('invalid_checkpoint', 'checkpoint');
        }
        $this->directory = $real;
        $this->path = $real.'/'.$job;
        $this->checkDirectory();
    }

    public function __debugInfo(): array { return ['job' => $this->job]; }

    public function __serialize(): array { throw new \LogicException('Upload checkpoints cannot be serialized.'); }

    public function status(): UploadStatus
    {
        $state = $this->load();
        return $state === null ? new UploadStatus('new', 0, 0, [], null) : self::snapshot($state);
    }

    /** @internal */
    public static function snapshot(array $state): UploadStatus
    {
        $numbers = array_keys($state['parts']);
        sort($numbers, SORT_NUMERIC);
        return new UploadStatus($state['state'], $state['attempt'], $state['revision'], $numbers, $state['object']);
    }

    /** @internal */
    public function exclusive(\Closure $run): mixed
    {
        $path = $this->path.'.lock';
        $this->checkDirectory();
        $lock = @fopen($path, 'xb');
        if (is_resource($lock)) {
            if (!@chmod($path, 0600)) {
                fclose($lock);
                throw new UploadException('checkpoint_io', 'lock');
            }
        } else {
            $lock = $this->openExisting($path);
        }
        if (!is_resource($lock)) {
            throw new UploadException('checkpoint_io', 'lock');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $busy)) {
                throw new UploadException($busy ? 'busy' : 'checkpoint_io', 'lock', (bool) $busy);
            }
            $this->locked = true;
            return $run($this->load());
        } finally {
            $this->locked = false;
            fclose($lock);
        }
    }

    private function load(): ?array
    {
        $this->checkDirectory();
        $file = $this->openExisting($this->path.'.json');
        if ($file === null) {
            return null;
        }
        try {
            $text = stream_get_contents($file, self::MAX_STATE + 1);
        } finally {
            fclose($file);
        }
        if (!is_string($text) || strlen($text) > self::MAX_STATE || ($text[64] ?? '') !== "\n") {
            throw new UploadException('invalid_checkpoint', 'checkpoint');
        }
        $json = substr($text, 65);
        if (!hash_equals($this->mac($json), substr($text, 0, 64))) {
            throw new UploadException('invalid_checkpoint', 'checkpoint');
        }
        try {
            $state = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new UploadException('invalid_checkpoint', 'checkpoint');
        }
        if (!is_array($state) || !$this->valid($state)) {
            throw new UploadException('invalid_checkpoint', 'checkpoint');
        }
        return $state;
    }

    /** @internal */
    public function save(array &$state): void
    {
        if (!$this->locked) {
            throw new \LogicException('An upload checkpoint write needs its task lock.');
        }
        $this->checkDirectory();
        $next = $state;
        ++$next['revision'];
        if (!$this->valid($next)) {
            throw new UploadException('invalid_checkpoint', 'checkpoint');
        }
        $json = json_encode($next, JSON_THROW_ON_ERROR);
        $text = $this->mac($json)."\n".$json;
        if (strlen($text) > self::MAX_STATE) {
            throw new UploadException('invalid_checkpoint', 'checkpoint');
        }
        $temp = $this->path.'.tmp-'.bin2hex(random_bytes(12));
        $file = @fopen($temp, 'xb');
        if (!is_resource($file)) {
            throw new UploadException('checkpoint_io', 'checkpoint');
        }
        try {
            if (!@chmod($temp, 0600) || @fwrite($file, $text) !== strlen($text) || !@fflush($file)
                || !@rename($temp, $this->path.'.json')) {
                throw new UploadException('checkpoint_io', 'checkpoint');
            }
            $state = $next;
        } finally {
            fclose($file);
            if (file_exists($temp)) {
                @unlink($temp);
            }
        }
    }

    /** @internal Release only a pre-submission or conclusively terminal local task. Keep the lock inode. */
    public function releaseLocal(): void
    {
        $this->exclusive(function (?array $state): void {
            if ($state === null) return;
            if (!in_array($state['state'], ['ready', 'verified', 'aborted'], true)) {
                throw new UploadException('cleanup_protected', 'cleanup');
            }
            if (!@unlink($this->path.'.json')) throw new UploadException('checkpoint_io', 'cleanup');
        });
    }

    private function mac(string $json): string
    {
        return hash_hmac('sha256', "php-ffmpeg:f25/1\0".$this->job."\0".$json, $this->key);
    }

    private function checkDirectory(): void
    {
        clearstatcache(true, $this->directory);
        $info = @lstat($this->directory);
        if ($info === false || ($info['mode'] & 0170077) !== 0040000
            || (function_exists('posix_geteuid') && $info['uid'] !== posix_geteuid())) {
            throw new UploadException('invalid_checkpoint', 'checkpoint');
        }
    }

    /** @return resource|null */
    private function openExisting(string $path)
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        if ($info === false) {
            return null;
        }
        if (($info['mode'] & 0170077) !== 0100000 || $info['nlink'] !== 1
            || (function_exists('posix_geteuid') && $info['uid'] !== posix_geteuid())) {
            throw new UploadException('invalid_checkpoint', 'checkpoint');
        }
        $file = @fopen($path, 'rb');
        $opened = is_resource($file) ? fstat($file) : false;
        if ($opened === false || $opened['dev'] !== $info['dev'] || $opened['ino'] !== $info['ino']) {
            if (is_resource($file)) {
                fclose($file);
            }
            throw new UploadException('checkpoint_io', 'checkpoint', true);
        }
        return $file;
    }

    private function valid(array $state): bool
    {
        $schema = $state['schema'] ?? null;
        $keys = ['schema', 'binding', 'run', 'attempt', 'revision', 'state', 'source', 'plan', 'upload', 'parts', 'object'];
        if ($schema === 'f25/2') {
            $keys[] = 'evidence';
        }
        if (array_keys($state) !== $keys || !in_array($schema, ['f25/1', 'f25/2'], true)
            || !self::digest($state['binding']) || !self::digest($state['run'])
            || !self::digest($state['source']) || !is_int($state['attempt']) || $state['attempt'] < 1 || $state['attempt'] > 1000
            || !is_int($state['revision']) || $state['revision'] < $state['attempt'] || $state['revision'] > 11000000
            || !in_array($state['state'], ['ready', 'initiating', 'uploading', 'completing', 'completion_unknown', 'verifying', 'verified', 'conflict', 'aborting', 'aborted'], true)
            || (in_array($state['state'], ['aborting', 'aborted'], true) && $schema !== 'f25/2')
            || !is_array($state['parts']) || !is_array($state['plan'])) {
            return false;
        }
        $plan = $state['plan'];
        if (array_keys($plan) !== ['bytes', 'threshold', 'partBytes', 'count', 'mode', 'integrity']
            || !is_int($plan['bytes']) || !is_int($plan['threshold']) || !is_int($plan['partBytes'])) {
            return false;
        }
        try {
            $expected = (new UploadOptions($plan['threshold'], $plan['partBytes'], 0,
                UploadOptions::MAX_BUFFER * UploadOptions::MAX_PARTS))->plan($plan['bytes']);
        } catch (\InvalidArgumentException | UploadException $e) {
            return false;
        }
        $multipart = $plan['mode'] === 'multipart';
        $phase = $state['state'];
        $upload = $state['upload'];
        if ($plan !== $expected || (!$multipart && ($upload !== null || $state['parts'] || in_array($phase, ['initiating', 'uploading', 'aborting', 'aborted'], true)))
            || ($upload !== null && !self::validUploadId($upload))
            || (in_array($phase, ['ready', 'initiating'], true) && ($upload !== null || $state['parts']))
            || ($multipart && in_array($phase, ['uploading', 'completing', 'completion_unknown', 'verifying', 'verified', 'aborting', 'aborted'], true) && $upload === null)
            || ($multipart && in_array($phase, ['completing', 'completion_unknown', 'verifying', 'verified'], true)
                && count($state['parts']) !== $plan['count'])) {
            return false;
        }
        foreach ($state['parts'] as $number => $part) {
            if (!is_int($number) || $number < 1 || $number > $plan['count'] || !is_array($part) || array_keys($part) !== [0, 1, 2]
                || $part[0] !== min($plan['partBytes'], $plan['bytes'] - ($number - 1) * $plan['partBytes'])
                || !self::digest($part[1]) || !is_string($part[2]) || !StoredPart::validTag($part[2])) {
                return false;
            }
        }
        $evidence = $state['evidence'] ?? null;
        if ($evidence !== null && ($phase !== 'verifying' || !is_array($evidence)
            || !in_array(array_keys($evidence), [['etag', 'version'], ['bytes', 'etag', 'version', 'marker']], true)
            || !is_string($evidence['etag']) || !StoredPart::validTag($evidence['etag']) || !self::version($evidence['version'])
            || (array_key_exists('bytes', $evidence) && ($evidence['bytes'] !== $plan['bytes'] || $evidence['marker'] !== $state['run'])))) {
            return false;
        }
        $object = $state['object'];
        return $phase === 'verified' ? is_array($object) && array_keys($object) === ['bytes', 'sha256', 'etag', 'version']
            && $object['bytes'] === $plan['bytes'] && $object['sha256'] === $state['source']
            && is_string($object['etag']) && StoredPart::validTag($object['etag'])
            && self::version($object['version'])
            : $object === null;
    }

    private static function version($value): bool
    {
        return $value === null || (is_string($value) && ObjectReceipt::validVersion($value));
    }

    private static function digest($value): bool
    {
        return is_string($value) && (bool) preg_match('/\A[a-f0-9]{64}\z/', $value);
    }

    /** @internal */
    public static function validUploadId($value): bool
    {
        return is_string($value) && (bool) preg_match('/\A[\x21-\x7e]{1,2048}\z/', $value);
    }
}
