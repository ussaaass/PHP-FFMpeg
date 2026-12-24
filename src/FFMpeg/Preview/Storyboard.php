<?php

declare(strict_types=1);

namespace FFMpeg\Preview;

use FFMpeg\Capabilities\FFMpegCapabilities;
use FFMpeg\Inspection\MediaInspector;
use Symfony\Component\Process\Process;

final class Storyboard
{
    public function __construct(private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe', private float $timeout = 3600)
    {
    }

    /** Generate private, unencrypted preview assets in a new local directory. */
    public function generate(string $path, string $directory, int $intervalSeconds = 5, int $columns = 2,
        int $rows = 2, string $format = 'jpeg'): array
    {
        if ($intervalSeconds < 1 || $intervalSeconds > 86400 || min($columns, $rows) < 1 || max($columns, $rows) > 16
            || !in_array($format, ['jpeg', 'webp'], true) || $directory === '' || str_contains($directory, '://')
            || !is_dir(dirname($directory)) || file_exists($directory) || is_link($directory)) {
            throw new \InvalidArgumentException('Expected a new directory, 1–86400 seconds, 1–16 cells per axis and jpeg or webp.');
        }
        $info = (new MediaInspector($this->ffprobe, $this->ffmpeg, $this->timeout))->inspect($path);
        foreach ($info['streams'] as $stream) {
            if ($stream['codec_type'] === 'video' && empty($stream['disposition']['attached_pic'])) {
                $video = $stream;
                break;
            }
        }
        $seconds = $video['durationSeconds'] ?? $info['format']['duration'] ?? null;
        if (!isset($video) || !is_numeric($seconds) || !is_finite((float) $seconds) || $seconds < 0.001 || $seconds > 86400) {
            throw new \UnexpectedValueException('Expected a timed video up to 24 hours.');
        }
        $durationMs = (int) round($seconds * 1000);
        $step = $intervalSeconds * 1000;
        $count = intdiv($durationMs + $step - 1, $step);
        $extension = $format === 'jpeg' ? 'jpg' : 'webp';
        if ($format === 'webp' && (new FFMpegCapabilities([$this->ffmpeg]))->inspect(true)['trials']['libwebp']['status'] !== 'passed') {
            throw new \RuntimeException('WebP encoding and readback required.');
        }
        if (!mkdir($directory, 0700)) throw new \RuntimeException('Cannot create storyboard directory.');
        try {
            // Round timestamps up so even a short final interval gets a frame. Count frames before tile pads the last page.
            $filter = "[0:{$video['index']}]setpts=PTS-STARTPTS,fps=1/$intervalSeconds:round=up,trim=end_frame=$count,"
                ."scale=w='min(160,90*dar)':h='min(90,160/dar)',setsar=1,pad=160:90:(ow-iw)/2:(oh-ih)/2,"
                ."split[check][cells];[cells]tile={$columns}x{$rows}[pages]";
            $process = new Process([$this->ffmpeg, '-nostdin', '-v', 'error', '-xerror', '-protocol_whitelist', 'file',
                '-i', realpath($path), '-filter_complex', $filter, '-map', '[pages]', '-c:v', $format === 'jpeg' ? 'mjpeg' : 'libwebp',
                '-f', 'image2', '-start_number', '1', "sheet-%05d.$extension", '-map', '[check]', '-threads', '1',
                '-f', 'framecrc', 'pipe:1'], realpath($directory), null, null, $this->timeout);
            if ($process->run() !== 0 || preg_match_all('/^0,/m', $process->getOutput()) !== $count) {
                throw new \RuntimeException('Storyboard extraction failed or missing frames.');
            }
            $cues = [];
            $vtt = "WEBVTT\n\n";
            for ($i = 0; $i < $count; ++$i) {
                $cell = $i % ($columns * $rows);
                $sheet = sprintf('sheet-%05d.%s', 1 + intdiv($i, $columns * $rows), $extension);
                if ($cell === 0) {
                    $size = getimagesize($directory.'/'.$sheet);
                    if (!$size || $size[0] !== 160 * $columns || $size[1] !== 90 * $rows || $size['mime'] !== 'image/'.$format) {
                        throw new \RuntimeException('Invalid storyboard sheet.');
                    }
                }
                $startMs = $i * $step;
                $endMs = min($durationMs, $startMs + $step);
                $x = ($cell % $columns) * 160;
                $y = intdiv($cell, $columns) * 90;
                $cues[] = compact('startMs', 'endMs', 'sheet', 'x', 'y');
                $vtt .= self::timestamp($startMs).' --> '.self::timestamp($endMs)."\n$sheet#xywh=$x,$y,160,90\n\n";
            }
            $index = ['durationMs' => $durationMs, 'width' => 160, 'height' => 90, 'cues' => $cues];
            foreach (['index.vtt' => $vtt, 'index.json' => json_encode($index, JSON_THROW_ON_ERROR)] as $file => $bytes) {
                if (file_put_contents($directory.'/'.$file, $bytes) !== strlen($bytes)) throw new \RuntimeException('Index write failed.');
            }
            return $index;
        } catch (\Throwable $error) {
            foreach (new \FilesystemIterator($directory) as $file) unlink($file->getPathname());
            rmdir($directory);
            throw $error;
        }
    }

    private static function timestamp(int $ms): string
    {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
