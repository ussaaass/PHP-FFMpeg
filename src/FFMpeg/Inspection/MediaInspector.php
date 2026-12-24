<?php

declare(strict_types=1);

namespace FFMpeg\Inspection;

use FFMpeg\Format\Hls\Vod\VodTranscoder;
use Symfony\Component\Process\Process;

final class MediaInspector
{
    public const QUICK = 'quick';
    public const SAMPLE = 'sample';
    public const PACKETS = 'packets';
    public const DECODE = 'decode';

    public function __construct(private string $ffprobe = 'ffprobe', private string $ffmpeg = 'ffmpeg', private float $timeout = 3600)
    {
        if (!$ffprobe || !$ffmpeg || !is_finite($timeout) || $timeout <= 0) throw new \InvalidArgumentException('Invalid inspection settings.');
    }

    /** Source tags are untrusted metadata. Do not include them in public logs. */
    public function inspect(string $path, string $mode = self::QUICK): array
    {
        if (!in_array($mode, [self::QUICK, self::SAMPLE, self::PACKETS, self::DECODE], true)) {
            throw new \InvalidArgumentException('Unknown inspection mode.');
        }
        $path = realpath($path);
        if (!$path || !is_file($path)) throw new \InvalidArgumentException('Local file required.');
        $info = (new VodTranscoder(timeoutSeconds: $this->timeout, ffprobe: $this->ffprobe))->probe($path);
        $stats = $mode === self::QUICK ? [] : $this->scan($path, $mode === self::SAMPLE);
        if ($mode === self::DECODE) {
            $process = new Process([$this->ffmpeg, '-nostdin', '-v', 'error', '-xerror', '-protocol_whitelist', 'file',
                '-i', $path, '-map', '0:v?', '-map', '0:a?', '-f', 'null', '-'], null, null, null, $this->timeout);
            if ($process->run() !== 0 || $process->getErrorOutput() !== '') throw new \UnexpectedValueException('Media decode failed.');
        }
        foreach ($info['streams'] as &$stream) {
            $stream['display'] = self::display($stream);
            $stream['packets'] = $stats[$stream['index']] ?? null;
            if (($stream['codec_type'] ?? null) === 'subtitle') $stream['subtitleValidated'] = false;
            $ticks = $stream['duration_ts'] ?? null;
            $stream['durationSeconds'] = is_numeric($ticks) && preg_match('~^([1-9]\d*)/([1-9]\d*)$~D', $stream['time_base'] ?? '', $m)
                ? (float) $ticks * $m[1] / $m[2] : null;
        }
        unset($stream);
        return ['mode' => $mode, 'decoded' => $mode === self::DECODE] + $info;
    }

    /** @internal */
    public static function display(array $stream): ?array
    {
        if (($stream['codec_type'] ?? null) !== 'video') return null;
        $rotation = 0;
        foreach ($stream['side_data_list'] ?? [] as $side) {
            if (!isset($side['rotation'])) continue;
            if (!is_numeric($side['rotation']) || fmod((float) $side['rotation'], 90.0) !== 0.0) return null;
            $rotation = ((int) $side['rotation'] % 360 + 360) % 360;
        }
        if (($stream['width'] ?? 0) < 1 || ($stream['height'] ?? 0) < 1
            || !preg_match('/^([1-9]\d*):([1-9]\d*)$/D', $stream['sample_aspect_ratio'] ?? '', $sar)) return null;
        $width = (int) round($stream['width'] * $sar[1] / $sar[2]);
        $height = $stream['height'];
        if ($rotation % 180) [$width, $height] = [$height, $width];
        return compact('width', 'height', 'rotation');
    }

    private function scan(string $path, bool $sample): array
    {
        $interval = $sample ? ['-read_intervals', '%+#256'] : [];
        $process = new Process([$this->ffprobe, '-v', 'error', '-protocol_whitelist', 'file', ...$interval,
            '-show_entries', 'packet=stream_index,duration,flags', '-of', 'compact=p=0:nk=0', $path], null, null, null, $this->timeout);
        $process->disableOutput();
        $stats = [];
        $pending = '';
        $failed = false;
        $exit = $process->run(static function ($type, $chunk) use (&$stats, &$pending, &$failed) {
            if ($failed || $type !== Process::OUT) { $failed = true; return; }
            $lines = explode("\n", $pending.$chunk);
            $pending = array_pop($lines);
            if (strlen($pending) > 4096) { $failed = true; return; }
            foreach ($lines as $line) {
                if (trim($line) === '') continue;
                if (!preg_match('/^stream_index=(\d+)\|duration=(\d+|N\/A)\|flags=([^|\r\n]+)/', $line, $m) || str_contains($m[3], 'C')) {
                    $failed = true;
                    return;
                }
                $id = (int) $m[1];
                $stats[$id] ??= ['count' => 0, 'keyframes' => 0, 'minTicks' => null, 'maxTicks' => null, 'unknownDurations' => 0];
                $row = &$stats[$id];
                ++$row['count'];
                if (str_contains($m[3], 'K')) ++$row['keyframes'];
                $ticks = (int) $m[2];
                if ($ticks < 1) ++$row['unknownDurations'];
                else {
                    $row['minTicks'] = min($row['minTicks'] ?? $ticks, $ticks);
                    $row['maxTicks'] = max($row['maxTicks'] ?? $ticks, $ticks);
                }
            }
        });
        if ($exit !== 0 || $failed || trim($pending) !== '' || !$stats) throw new \UnexpectedValueException('Media packet scan failed.');
        return $stats;
    }
}
