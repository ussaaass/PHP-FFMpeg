<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Workflow;

use FFMpeg\Format\Hls\RunReport;

/** @internal Only the encoder's finite VOD grammar is admissible. */
final class RenditionFiles
{
    private static function regular(string $file, int $max): int
    {
        clearstatcache(true, $file);
        WorkflowCheckpoint::check(!is_link($file) && is_file($file) && filetype($file) === 'file'
            && stat($file)['nlink'] === 1 && filesize($file) > 0 && filesize($file) <= $max);
        return filesize($file);
    }

    public static function inspect(string $base, string $id, ?WorkflowControl $control = null): array
    {
        $dir = $base.'/v'.$id;
        WorkflowCheckpoint::check(!is_link($base) && is_dir($base) && !is_link($dir) && is_dir($dir));
        $index = $dir.'/index.m3u8';
        self::regular($index, 524288);
        $lines = file($index, FILE_IGNORE_NEW_LINES);
        WorkflowCheckpoint::check($lines && array_shift($lines) === '#EXTM3U' && array_pop($lines) === '#EXT-X-ENDLIST');
        $names = ['index.m3u8', 'init_'.$id.'.mp4'];
        $times = [];
        $map = false;
        $pending = false;
        foreach ($lines as $line) {
            if ($pending) {
                WorkflowCheckpoint::check($line === sprintf('segment_%05d.m4s', count($times) - 1));
                $names[] = $line;
                $pending = false;
            } elseif ($line === '#EXT-X-MAP:URI="'.$names[1].'"') {
                WorkflowCheckpoint::check(!$map && !$times);
                $map = true;
            } elseif (preg_match('/^#EXTINF:([0-9]+(?:\.[0-9]+)?),$/D', $line, $match)) {
                WorkflowCheckpoint::check($map && count($times) < 4096 && (float) $match[1] > 0 && (float) $match[1] <= 2.1);
                $times[] = (int) round((float) $match[1] * 1000000);
                $pending = true;
            } else {
                WorkflowCheckpoint::check((bool) preg_match('/^#EXT-X-(?:VERSION:\d+|TARGETDURATION:\d+|MEDIA-SEQUENCE:0|PLAYLIST-TYPE:VOD|INDEPENDENT-SEGMENTS)$/D', $line));
            }
        }
        WorkflowCheckpoint::check(!$pending && $times && count(scandir($dir)) === count($names) + 2);
        $files = [];
        $bytes = 0;
        foreach ($names as $name) {
            $control?->guard();
            $size = self::regular($dir.'/'.$name, 268435456);
            $bytes += $size;
            WorkflowCheckpoint::check($bytes <= 17179869184);
            $files[] = ['path' => 'v'.$id.'/'.$name, 'bytes' => $size, 'sha256' => RunReport::fingerprint($dir.'/'.$name)];
        }
        return compact('bytes', 'files', 'times');
    }

    public static function transfer(string $from, string $to, string $id, array $inventory, ?WorkflowControl $control = null): void
    {
        WorkflowCheckpoint::check(mkdir($to.'/v'.$id, 0700));
        foreach ($inventory['files'] as $entry) {
            $control?->guard();
            $path = $entry['path'];
            WorkflowCheckpoint::check(copy($from.'/'.$path, $to.'/'.$path));
        }
        WorkflowCheckpoint::check(self::inspect($to, $id, $control) === $inventory);
    }

    /** A positive finite HLS target duration is required even for a single sub-half-second segment. */
    public static function normalizeShortTarget(string $base, string $id, array $inventory): array
    {
        WorkflowCheckpoint::check(count($inventory['times']) === 1 && $inventory['times'][0] > 0 && $inventory['times'][0] < 500000);
        $path = $base.'/v'.$id.'/index.m3u8';
        $body = file_get_contents($path);
        WorkflowCheckpoint::check(is_string($body));
        $normalized = preg_replace('/^#EXT-X-TARGETDURATION:0$/m', '#EXT-X-TARGETDURATION:1', $body);
        if ($normalized === $body) return $inventory;
        WorkflowCheckpoint::check(file_put_contents($path, $normalized) === strlen($normalized));
        return self::inspect($base, $id);
    }
}
