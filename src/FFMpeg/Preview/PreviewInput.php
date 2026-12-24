<?php

declare(strict_types=1);

namespace FFMpeg\Preview;

use FFMpeg\Capabilities\FFMpegCapabilities;
use FFMpeg\Inspection\MediaInspector;
use FFMpeg\Inspection\MediaQualityInspector;

/** @internal Shared source and output checks for previews. */
final class PreviewInput
{
    /** @return array{int, int, string} Absolute stream index, duration in milliseconds and file extension. */
    public static function inspect(string $path, string $directory, string $format, string $ffprobe, string $ffmpeg, float $timeout,
        bool $allowJpegFallback = false): array
    {
        if (!in_array($format, ['jpeg', 'webp'], true)) throw new \InvalidArgumentException('Expected jpeg or webp.');
        [$index, $duration] = self::video($path, $directory, $ffprobe, $ffmpeg, $timeout);
        if ($format === 'webp' && (new FFMpegCapabilities([$ffmpeg]))->inspect(true)['trials']['libwebp']['status'] !== 'passed') {
            if (!$allowJpegFallback) throw new \RuntimeException('WebP encoding and readback required.');
            trigger_error('FFmpeg libwebp unavailable or WebP trial failed; generating JPEG covers instead.', E_USER_WARNING);
            $format = 'jpeg';
        }
        return [$index, $duration, $format === 'jpeg' ? 'jpg' : 'webp'];
    }

    public static function video(string $path, string $directory, string $ffprobe, string $ffmpeg, float $timeout): array
    {
        if ($directory === '' || str_contains($directory, '://')
            || !is_dir(dirname($directory)) || file_exists($directory) || is_link($directory)) {
            throw new \InvalidArgumentException('Expected a new local directory.');
        }
        $info = (new MediaInspector($ffprobe, $ffmpeg, $timeout))->inspect($path);
        foreach ($info['streams'] as $stream) {
            if (($stream['codec_type'] ?? '') === 'video' && empty($stream['disposition']['attached_pic'])) {
                $video = $stream;
                break;
            }
        }
        $seconds = $video['durationSeconds'] ?? $info['format']['duration'] ?? null;
        if (!isset($video) || !is_numeric($seconds) || !is_finite((float) $seconds) || $seconds < 0.001 || $seconds > 86400) {
            throw new \UnexpectedValueException('Expected a timed video up to 24 hours.');
        }
        return [$video['index'], (int) round($seconds * 1000)];
    }

    public static function intervals(string $path, int $index, string $ffprobe, string $ffmpeg, float $timeout): array
    {
        $report = (new MediaQualityInspector($ffprobe, $ffmpeg, $timeout))->inspect($path);
        $video = array_column($report['streams'], null, 'index')[$index] ?? null;
        if ($report['status'] !== 'complete' || !$video || $video['backwardDts']) {
            throw new \UnexpectedValueException('Preview requires complete QC and ordered video timestamps.');
        }
        return $video['intervals'];
    }
}
