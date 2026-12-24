<?php

declare(strict_types=1);

namespace FFMpeg\Preview;

use FFMpeg\Inspection\MediaQualityInspector;
use Symfony\Component\Process\Process;

final class CoverSelector
{
    private const FRAME_BYTES = 128 * 72;

    public function __construct(private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe', private float $timeout = 3600)
    {
    }

    /** Return ranked private covers. Manual selection overrides content warnings only. */
    public function generate(string $path, string $directory, int $limit = 3, int $width = 640, int $height = 360,
        string $format = 'jpeg', ?int $manualMs = null): array
    {
        if ($limit < 1 || $limit > 10 || min($width, $height) < 16 || max($width, $height) > 4096 || $width % 2 || $height % 2) {
            throw new \InvalidArgumentException('Expected 1–10 covers and even dimensions from 16 to 4096.');
        }
        [$index, $durationMs, $extension] = PreviewInput::inspect($path, $directory, $format, $this->ffprobe, $this->ffmpeg,
            $this->timeout, allowJpegFallback: true);
        $fallback = $format === 'webp' && $extension === 'jpg';
        if ($fallback) $format = 'jpeg';
        if ($manualMs !== null && ($manualMs < 0 || $manualMs >= $durationMs)) {
            throw new \InvalidArgumentException('Manual time outside the video.');
        }
        $report = (new MediaQualityInspector($this->ffprobe, $this->ffmpeg, $this->timeout))->inspect($path);
        $video = array_column($report['streams'], null, 'index')[$index] ?? null;
        if ($report['status'] !== 'complete' || !$video || $video['backwardDts']) {
            throw new \UnexpectedValueException('Cover selection requires complete QC and ordered video timestamps.');
        }
        if (!mkdir($directory, 0700)) throw new \RuntimeException('Cannot create cover directory.');
        try {
            if ($durationMs < 1000 && $manualMs === null) return [];
            $pixels = $this->sample(realpath($path), $directory, $index, $durationMs, $width, $height, $extension, $manualMs);
            $files = [];
            foreach (new \FilesystemIterator($directory) as $file) $files[] = $file->getFilename();
            sort($files, SORT_STRING);
            if (!$files || count($files) > ($manualMs === null ? 32 : 1) || strlen($pixels) !== count($files) * self::FRAME_BYTES) {
                throw new \RuntimeException('Missing cover frame or mismatched sample timestamps.');
            }
            $ranked = [];
            foreach ($files as $i => $file) {
                $size = getimagesize($directory.'/'.$file);
                if (!$size || $size[0] !== $width || $size[1] !== $height || $size['mime'] !== 'image/'.$format
                    || !preg_match('/^cover-(\d{9})\.(jpg|webp)$/D', $file, $match)) {
                    throw new \RuntimeException('Invalid cover image.');
                }
                $timeMs = (int) $match[1];
                if ($timeMs >= $durationMs || ($manualMs !== null && $timeMs < $manualMs)) {
                    throw new \RuntimeException('Unexpected cover timestamp.');
                }
                $frame = substr($pixels, $i * self::FRAME_BYTES, self::FRAME_BYTES);
                $candidate = self::assess($frame, $timeMs, $durationMs, $video['intervals']);
                if ($manualMs === null && $candidate['warnings']) continue;
                if ($fallback) $candidate['warnings'][] = 'webp_unavailable';
                if ($manualMs !== null) $candidate['reasons'][] = 'manual';
                $ranked[] = compact('file', 'timeMs') + $candidate;
            }
            usort($ranked, static fn ($a, $b) => ($b['score'] <=> $a['score']) ?: ($a['timeMs'] <=> $b['timeMs']));
            $selected = [];
            foreach ($ranked as $candidate) {
                foreach ($selected as $other) {
                    if (abs($other['timeMs'] - $candidate['timeMs']) < $durationMs / 20
                        || self::similar($other['blocks'], $candidate['blocks'])) continue 2;
                }
                $selected[$candidate['file']] = $candidate;
                if (count($selected) === $limit) break;
            }
            foreach (array_diff($files, array_keys($selected)) as $file) {
                if (!unlink($directory.'/'.$file)) throw new \RuntimeException('Cannot discard unused cover.');
            }
            foreach (array_keys($selected) as $file) unset($selected[$file]['blocks']);
            return array_values($selected);
        } catch (\Throwable $error) {
            foreach (new \FilesystemIterator($directory) as $file) unlink($file->getPathname());
            rmdir($directory);
            throw $error;
        }
    }

    private function sample(string $path, string $directory, int $index, int $durationMs, int $width, int $height,
        string $extension, ?int $manualMs): string
    {
        $step = max(100, (int) ceil($durationMs / 32));
        $selection = $manualMs === null
            ? "select='isnan(prev_selected_pts)+gt(floor(pts/$step),floor(prev_selected_pts/$step))',trim=end_frame=32"
            : "select='gte(pts,$manualMs)',trim=end_frame=1";
        // Split after selection so the score and encoded image share the same frame even with variable frame rates.
        $filter = "[0:$index]setpts=PTS-STARTPTS,settb=1/1000,$selection,split[analysis][image];"
            ."[analysis]scale=128:72,format=gray[gray];"
            ."[image]scale=w='min($width,$height*dar)':h='min($height,$width/dar)',setsar=1,"
            ."pad=$width:$height:(ow-iw)/2:(oh-ih)/2[out]";
        $process = new Process([$this->ffmpeg, '-nostdin', '-v', 'error', '-xerror', '-protocol_whitelist', 'file', '-i', $path,
            '-filter_complex', $filter, '-map', '[out]', '-c:v', $extension === 'jpg' ? 'mjpeg' : 'libwebp',
            '-fps_mode', 'passthrough', '-enc_time_base', '1:1000', '-frame_pts', '1', '-f', 'image2', "cover-%09d.$extension",
            '-map', '[gray]', '-threads', '1', '-fps_mode', 'passthrough', '-f', 'rawvideo', 'pipe:1'], $directory, null, null, $this->timeout);
        if ($process->run() !== 0 || $process->getErrorOutput() !== '') throw new \RuntimeException('Cover extraction failed.');
        return $process->getOutput();
    }

    private static function assess(string $frame, int $timeMs, int $durationMs, array $intervals): array
    {
        $warnings = [];
        if ($timeMs < $durationMs * 0.1 || $timeMs >= $durationMs * 0.9) $warnings[] = 'near_boundary';
        foreach ($intervals as $kind => $ranges) {
            foreach ($ranges as $range) {
                if ($timeMs >= round($range['start'] * 1000) && ($range['end'] === null || $timeMs < round($range['end'] * 1000))) {
                    $warnings[] = $kind;
                    break;
                }
            }
        }
        // Measure on unpadded luminance. Average 8x8 blocks for a compact comparison independent of compression noise.
        $blocks = array_fill(0, 16 * 9, 0);
        $sum = $squares = $clipped = $edges = 0;
        for ($i = 0; $i < self::FRAME_BYTES; ++$i) {
            $v = ord($frame[$i]);
            $sum += $v;
            $squares += $v * $v;
            if ($v <= 8 || $v >= 247) ++$clipped;
            $x = $i % 128;
            $blocks[intdiv($i, 1024) * 16 + intdiv($x, 8)] += $v;
            if ($x > 0 && $x < 127 && $i >= 128 && $i < self::FRAME_BYTES - 128) {
                $edges += abs(4 * $v - ord($frame[$i-1]) - ord($frame[$i+1]) - ord($frame[$i-128]) - ord($frame[$i+128]));
            }
        }
        $brightness = $sum / self::FRAME_BYTES;
        $contrast = sqrt(max(0, $squares / self::FRAME_BYTES - $brightness ** 2));
        $sharpness = $edges / (126 * 70);
        $clippedRatio = $clipped / self::FRAME_BYTES;
        if ($brightness < 30 || $brightness > 225 || $clippedRatio > 0.65) $warnings[] = 'poor_exposure';
        if ($contrast < 15) $warnings[] = 'low_contrast';
        if ($sharpness < 3) $warnings[] = 'blur';
        $exposure = (1 - abs($brightness - 127.5) / 127.5) * (1 - $clippedRatio);
        $score = round(45 * min(1, $sharpness / 30) + 30 * min(1, $contrast / 64) + 25 * $exposure, 2);
        $reasons = [];
        if ($sharpness >= 3) $reasons[] = 'sharp';
        if ($contrast >= 15) $reasons[] = $contrast >= 64 ? 'high_contrast' : 'contrast';
        if (!in_array('poor_exposure', $warnings, true)) $reasons[] = $exposure >= 0.8 ? 'balanced_exposure' : 'exposure';
        $metrics = array_map(static fn ($v) => round($v, 4), compact('brightness', 'contrast', 'sharpness', 'clippedRatio'));
        return compact('score', 'metrics', 'reasons', 'warnings', 'blocks');
    }

    private static function similar(array $left, array $right): bool
    {
        $distance = 0;
        foreach ($left as $i => $sum) $distance += abs($sum - $right[$i]);
        return $distance < 8 * self::FRAME_BYTES;
    }
}
