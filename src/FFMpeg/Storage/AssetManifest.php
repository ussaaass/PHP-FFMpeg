<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

use FFMpeg\Format\Hls\Workflow\RenditionFiles;
use FFMpeg\Format\Hls\Workflow\WorkflowCheckpoint;

/** Inventory derived from an authenticated F24 completed publication. */
final class AssetManifest
{
    public const MAX_OBJECTS = 4096;
    public const MAX_BYTES = 4194304;
    public const MAX_MEDIA_BYTES = 17179869184;
    public const MAX_OBJECT_BYTES = 268435456;
    public const MAX_RENDITIONS = 16;

    private function __construct(private string $directory, private array $body)
    {
    }

    public static function fromWorkflow(string $directory, WorkflowCheckpoint $checkpoint, string $asset,
        string $version, ?TransferControl $control = null): self
    {
        self::check(self::validId($asset) && self::validId($version));
        $state = $checkpoint->status();
        self::check(($state['status'] ?? null) === 'completed' && isset($state['publication']['proof']));
        self::check(count($state['tracks']) <= self::MAX_RENDITIONS);
        $proof = $state['publication']['proof'];
        clearstatcache(true);
        $stat = @lstat($directory);
        self::check($stat !== false && ($stat['mode'] & 0170000) === 0040000
            && realpath($directory) === $directory && $stat['dev'] === $proof['device'] && $stat['ino'] === $proof['inode']);
        $master = $directory.'/master.m3u8';
        $stat = @lstat($master);
        self::check($stat !== false && ($stat['mode'] & 0170000) === 0100000 && $stat['nlink'] === 1
            && $stat['ino'] === $proof['masterInode'] && $stat['size'] === $proof['masterBytes'] && $stat['size'] <= 131072);
        $text = @file_get_contents($master, false, null, 0, 131073);
        self::check(is_string($text) && hash('sha256', $text) === $proof['masterSha256']);
        $lines = explode("\n", rtrim($text, "\n"));
        self::check(array_shift($lines) === '#EXTM3U' && array_shift($lines) === '#EXT-X-VERSION:7');
        $refs = [];
        $timing = [];
        $files = ['master.m3u8' => self::entry($stat['size'], $proof['masterSha256'], 'playlist', [])];
        $total = $stat['size'];
        foreach ($state['identity']['tracks'] as [$id]) {
            $control?->guard('inventory');
            $variant = $state['tracks']['v'.$id];
            $path = 'v'.$id.'/index.m3u8';
            self::check(($variant['validated'] ?? null) === true && array_shift($lines) === $variant['variant']
                && array_shift($lines) === $path && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $id));
            $inventory = RenditionFiles::inspect($directory, $id);
            self::check($inventory === $variant['inventory']);
            $refs[] = $path;
            $timing[$path] = $inventory['times'];
            $segments = array_column(array_slice($inventory['files'], 1), 'path');
            foreach ($inventory['files'] as $entry) {
                $name = $entry['path'];
                self::check(!isset($files[$name]));
                $type = $name === $path ? 'playlist' : (str_ends_with($name, '.mp4') ? 'init' : 'segment');
                $files[$name] = self::entry($entry['bytes'], $entry['sha256'], $type, $type === 'playlist' ? $segments : []);
                $total += $entry['bytes'];
                self::check(count($files) <= self::MAX_OBJECTS && $total <= self::MAX_MEDIA_BYTES);
            }
        }
        self::check(!$lines && $refs && count($refs) === count($state['tracks'])
            && count(scandir($directory)) === count($refs) + 3);
        $files['master.m3u8']['refs'] = $refs;
        return new self($directory, ['schema' => 'f25-asset/1', 'asset' => $asset, 'version' => $version,
            'source' => $state['identity']['source'], 'validation' => 'f24/1', 'entry' => 'master.m3u8',
            'timingUs' => $timing, 'files' => $files]);
    }

    private static function entry(int $bytes, string $sha256, string $type, array $refs): array
    {
        self::check($bytes > 0 && $bytes <= self::MAX_OBJECT_BYTES);
        return compact('bytes', 'sha256', 'type', 'refs') + ['mime' => self::mime($type)];
    }

    /** @internal */
    public static function mime(string $type): string
    {
        return match ($type) {
            'playlist' => 'application/vnd.apple.mpegurl',
            'init' => 'video/mp4',
            'segment' => 'video/iso.segment',
        };
    }

    /** Preserve an already verified inventory independently of the F24 private checkpoint. Store privately. */
    public function seal(string $key): string
    {
        if (strlen($key) < 32) throw new \InvalidArgumentException('Invalid inventory key.');
        $json = json_encode([$this->directory, $this->body], JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_BYTES) throw new UploadException('budget', 'inventory');
        return self::mac($json, $key)."\n".$json;
    }

    /** Restore only an inventory produced before F24 checkpoint release. Upload rechecks every file digest. */
    public static function restore(string $sealed, string $key): self
    {
        self::check(strlen($key) >= 32 && strlen($sealed) <= self::MAX_BYTES + 65 && ($sealed[64] ?? '') === "\n");
        $json = substr($sealed, 65);
        self::check(hash_equals(self::mac($json, $key), substr($sealed, 0, 64)));
        $value = json_decode($json, true, 16);
        self::check(is_array($value) && count($value) === 2 && is_string($value[0] ?? null) && is_array($value[1] ?? null)
            && ($value[1]['schema'] ?? null) === 'f25-asset/1' && realpath($value[0]) === $value[0]);
        return new self($value[0], $value[1]);
    }

    private static function mac(string $json, string $key): string
    {
        return hash_hmac('sha256', "php-ffmpeg:f25-asset/1\0".$json, $key);
    }

    public function body(): array { return $this->body; }
    public function directory(): string { return $this->directory; }

    /** @internal */
    public static function validId(string $id): bool { return (bool) preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $id); }

    private static function check(bool $ok): void
    {
        if (!$ok) throw new UploadException('invalid_asset', 'inventory');
    }
}
