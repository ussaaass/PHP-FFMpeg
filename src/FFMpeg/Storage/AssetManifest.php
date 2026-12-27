<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

use FFMpeg\Format\Hls\Workflow\RenditionFiles;
use FFMpeg\Format\Hls\Workflow\WorkflowCheckpoint;
use FFMpeg\Format\Hls\Workflow\WorkflowMediaCoverage;

/** Inventory derived from an authenticated F24 completed publication. */
final class AssetManifest
{
    public const MAX_OBJECTS = 4096;
    public const MAX_BYTES = 4194304;
    public const MAX_MEDIA_BYTES = 17179869184;
    public const MAX_OBJECT_BYTES = 268435456;
    public const MAX_RENDITIONS = 16;

    private function __construct(private string $directory, private array $body, private array $location)
    {
    }

    public static function fromWorkflow(string $directory, WorkflowCheckpoint $checkpoint, string $asset,
        string $version, ?TransferControl $control = null): self
    {
        self::check(self::validId($asset) && self::validId($version));
        $control?->guard('inventory');
        $state = $checkpoint->status();
        self::check(($state['status'] ?? null) === 'completed' && isset($state['publication']['proof']));
        $intent = $state['publication'];
        $coverage = $intent['coverage'] ?? null;
        if (($coverage['schema'] ?? null) !== 'f24-coverage/1') {
            throw new UploadException('media_coverage_required', 'inventory');
        }
        self::check(($coverage['binding'] ?? null) === WorkflowMediaCoverage::binding($state, $intent, $coverage)
            && $intent['plan'] === $state['identity']['plan'] && $intent['run'] === $state['run'] && $intent['job'] === $state['job']);
        self::check(count($state['tracks']) <= self::MAX_RENDITIONS);
        $proof = $intent['proof'];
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
        $body = ['schema' => 'f25-asset/2', 'asset' => $asset, 'version' => $version,
            'source' => $state['identity']['source'], 'validation' => 'f24-coverage/1', 'entry' => 'master.m3u8',
            'timingUs' => $timing, 'files' => $files, 'coverage' => $coverage];
        $body['inventorySha256'] = self::inventoryDigest($body);
        self::validate($body, false);
        $control?->guard('inventory');
        return new self($directory, $body, $proof);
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
        $json = json_encode([$this->directory, $this->body, $this->location], JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_BYTES) throw new UploadException('budget', 'inventory');
        return self::mac($json, $key)."\n".$json;
    }

    /** Restore only an inventory produced before F24 checkpoint release. Upload rechecks every file digest. */
    public static function restore(string $sealed, string $key): self
    {
        self::check(strlen($key) >= 32 && strlen($sealed) <= self::MAX_BYTES + 65 && ($sealed[64] ?? '') === "\n");
        $json = substr($sealed, 65);
        $mac = substr($sealed, 0, 64);
        if (hash_equals(hash_hmac('sha256', "php-ffmpeg:f25-asset/1\0".$json, $key), $mac)) {
            throw new UploadException('media_coverage_required', 'inventory');
        }
        self::check(hash_equals(self::mac($json, $key), $mac));
        $value = json_decode($json, true, 16);
        self::check(is_array($value) && array_keys($value) === [0, 1, 2] && is_string($value[0]) && is_array($value[1])
            && is_array($value[2]) && realpath($value[0]) === $value[0]);
        [$directory, $body, $location] = $value;
        self::validate($body, false);
        clearstatcache(true);
        $stat = @lstat($directory);
        $master = @lstat($directory.'/master.m3u8');
        self::check($stat && $master && ($stat['mode'] & 0170000) === 0040000 && ($master['mode'] & 0170000) === 0100000
            && $master['nlink'] === 1 && $location === ['device' => $stat['dev'], 'inode' => $stat['ino'],
                'masterInode' => $master['ino'], 'masterBytes' => $master['size'], 'masterSha256' => $body['files']['master.m3u8']['sha256']]);
        return new self($directory, $body, $location);
    }

    private static function mac(string $json, string $key): string
    {
        return hash_hmac('sha256', "php-ffmpeg:f25-asset/2\0".$json, $key);
    }

    private static function inventoryDigest(array $body): string
    {
        unset($body['inventorySha256']);
        foreach ($body['files'] as &$entry) unset($entry['receipt']);
        return hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @internal Validate both sealed inventories and remote manifests, excluding receipts from the local digest. */
    public static function validate(array $body, bool $remote): void
    {
        self::check(array_keys($body) === ['schema', 'asset', 'version', 'source', 'validation', 'entry', 'timingUs', 'files', 'coverage', 'inventorySha256']
            && $body['schema'] === 'f25-asset/2' && $body['validation'] === 'f24-coverage/1'
            && is_string($body['asset']) && self::validId($body['asset']) && is_string($body['version']) && self::validId($body['version'])
            && $body['entry'] === 'master.m3u8' && VerifiedRead::digest($body['source']) && is_array($body['files'])
            && count($body['files']) <= self::MAX_OBJECTS && is_array($body['timingUs']) && is_array($body['coverage']));
        AssetPublisher::validateFiles($body['files'], $body['timingUs'], $remote);
        $coverage = $body['coverage'];
        self::check(array_keys($coverage) === ['schema', 'source', 'period', 'video', 'audio', 'tracks', 'binding']
            && $coverage['schema'] === $body['validation'] && $coverage['source'] === $body['source']
            && VerifiedRead::digest($coverage['binding']) && is_array($coverage['tracks'])
            && self::positive($coverage['period']) && $body['inventorySha256'] === self::inventoryDigest($body));
        self::checkStats($coverage['video'], false);
        if ($coverage['audio'] !== null) self::checkStats($coverage['audio'], true);
        $tracks = [];
        foreach ($body['timingUs'] as $path => $times) {
            $id = dirname($path);
            $tracks[] = $id;
            $track = $coverage['tracks'][$id] ?? null;
            self::check(is_array($track) && array_keys($track) === ['video', 'audio']);
            self::checkStats($track['video'], false);
            self::check($track['video']['frames'] === $coverage['video']['frames']
                && ($track['audio'] === null) === ($coverage['audio'] === null));
            if ($track['audio'] !== null) self::checkStats($track['audio'], true);
        }
        self::check($tracks === array_keys($coverage['tracks']));
    }

    private static function positive($value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value) && $value > 0;
    }

    private static function checkStats($stats, bool $audio): void
    {
        self::check(is_array($stats) && array_keys($stats) === ($audio ? ['frames', 'first', 'end', 'rate', 'samples'] : ['frames', 'first', 'end'])
            && is_int($stats['frames']) && $stats['frames'] > 0 && $stats['frames'] <= 5000000
            && (is_int($stats['first']) || is_float($stats['first'])) && (is_int($stats['end']) || is_float($stats['end']))
            && is_finite($stats['first']) && is_finite($stats['end']) && $stats['end'] > $stats['first']
            && (!$audio || (is_int($stats['rate']) && $stats['rate'] > 0 && is_int($stats['samples']) && $stats['samples'] > 0)));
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
