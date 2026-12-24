<?php

declare(strict_types=1);

namespace FFMpeg\Preview;

use FFMpeg\Inspection\MediaInspector;
use Symfony\Component\Process\Process;

final class MotionPreview
{
    public function __construct(private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe', private float $timeout = 3600)
    {
    }

    /** @param int[] $timesMs F06 timestamps in playback order
     *  @param array<array{int,int}> $excludeMs Half-open source intervals
     */
    public function generate(string $path, string $directory, array $timesMs, int $segmentMs = 2000,
        int $width = 320, int $height = 180, int $fps = 15, int $maxBytes = 2097152, array $excludeMs = []): ?array
    {
        if (!$timesMs || count($timesMs) > 5 || $segmentMs < 1 || count($timesMs) * $segmentMs > 30000
            || min($width, $height) < 16 || max($width, $height) > 1920 || $width % 2 || $height % 2
            || $fps < 1 || $fps > 60 || $maxBytes < 1) {
            throw new \InvalidArgumentException('Invalid motion preview settings.');
        }
        [$index, $duration] = PreviewInput::video($path, $directory, $this->ffprobe, $this->ffmpeg, $this->timeout);
        foreach ($timesMs as $time) {
            if (!is_int($time) || $time < 0 || $time >= $duration) throw new \InvalidArgumentException('Invalid preview timestamp.');
        }
        foreach ($excludeMs as $range) {
            if (!is_array($range) || array_keys($range) !== [0, 1] || !is_int($range[0]) || !is_int($range[1])
                || $range[0] < 0 || $range[0] >= $range[1]) throw new \InvalidArgumentException('Invalid excluded interval.');
        }
        foreach (PreviewInput::intervals($path, $index, $this->ffprobe, $this->ffmpeg, $this->timeout) as $ranges) {
            foreach ($ranges as $range) {
                $excludeMs[] = [(int) floor($range['start'] * 1000), $range['end'] === null ? $duration : (int) ceil($range['end'] * 1000)];
            }
        }
        $segments = [];
        foreach ($timesMs as $startMs) {
            $endMs = min($duration, $startMs + $segmentMs);
            foreach ($excludeMs as [$from, $to]) {
                if ($startMs < $to) $endMs = min($endMs, $from);
            }
            $frames = intdiv(($endMs - $startMs) * $fps, 1000);
            if ($frames > 0) $segments[] = compact('startMs', 'endMs', 'frames');
        }
        if (!$segments) return null;

        // Trim before frame-rate conversion so no frame from an excluded range can enter a segment.
        $count = count($segments);
        $inputs = $outputs = $filters = '';
        foreach ($segments as $i => ['startMs' => $start, 'endMs' => $end, 'frames' => $frames]) {
            $inputs .= "[s$i]";
            $outputs .= "[v$i]";
            $filters .= "[s$i]trim=start_pts=$start:end_pts=$end,setpts=PTS-STARTPTS,"
                ."fps=$fps:round=up,trim=end_frame=$frames,scale=w='min($width,$height*dar)':h='min($height,$width/dar)',"
                ."setsar=1,pad=$width:$height:(ow-iw)/2:(oh-ih)/2,format=yuv420p[v$i];";
        }
        $filter = "[0:$index]setpts=PTS-STARTPTS,settb=1/1000,split=$count$inputs;$filters$outputs"
            ."concat=n=$count:v=1:a=0,settb=1/$fps,setpts=N[out]";
        if (!mkdir($directory, 0700)) throw new \RuntimeException('Cannot create preview directory.');
        $file = 'preview.mp4';
        $target = $directory.'/'.$file;
        try {
            $process = new Process([$this->ffmpeg, '-nostdin', '-v', 'error', '-xerror', '-protocol_whitelist', 'file',
                '-i', realpath($path), '-filter_complex', $filter, '-map', '[out]', '-map_metadata', '-1', '-map_chapters', '-1',
                '-an', '-c:v', 'libx264', '-crf', '23', '-r', (string) $fps, '-movflags', '+faststart', $file], $directory, null, null, $this->timeout);
            if ($process->run() !== 0 || $process->getErrorOutput() !== '' || !is_file($target)) {
                throw new \RuntimeException('Motion preview encoding failed.');
            }
            $bytes = filesize($target);
            if (!$bytes || $bytes > $maxBytes) throw new \RuntimeException('Motion preview outside byte budget.');
            $info = (new MediaInspector($this->ffprobe, $this->ffmpeg, $this->timeout))->inspect($target, MediaInspector::DECODE);
            $track = $info['streams'][0];
            $seconds = array_sum(array_column($segments, 'frames')) / $fps;
            if (count($info['streams']) !== 1 || $track['codec_name'] !== 'h264' || $track['width'] !== $width
                || $track['height'] !== $height || abs($track['durationSeconds'] - $seconds) > 0.0001) {
                throw new \UnexpectedValueException('Invalid motion preview track or duration.');
            }
            $durationMs = (int) round($seconds * 1000);
            return compact('file', 'bytes', 'durationMs', 'width', 'height', 'fps', 'segments');
        } catch (\Throwable $error) {
            if (is_file($target)) unlink($target);
            rmdir($directory);
            throw $error;
        }
    }
}
