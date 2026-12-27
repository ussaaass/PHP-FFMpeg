<?php

declare(strict_types=1);

namespace FFMpeg\Inspection;

use FFMpeg\Capabilities\FFMpegCapabilities;
use Symfony\Component\Process\Process;

/** Full-reference metrics for short immutable local samples. */
final class VideoQualityComparator
{
    private const COLORS = ['color_range', 'color_space', 'color_primaries', 'color_transfer'];

    public function __construct(private string $ffprobe = 'ffprobe', private string $ffmpeg = 'ffmpeg', private float $timeout = 3600)
    {
    }

    public function compare(string $reference, string $rendition, int $segmentMs = 2000, string $model = 'vmaf_v0.6.1'): array
    {
        if ($segmentMs < 100 || $segmentMs > 86400000 || !preg_match('/^vmaf_[a-zA-Z0-9_.-]{1,64}$/D', $model)) {
            throw new \InvalidArgumentException('Expected a 100 ms to 24 h window and a built-in VMAF version.');
        }
        $inspector = new MediaInspector($this->ffprobe, $this->ffmpeg, $this->timeout);
        $caps = (new FFMpegCapabilities([$this->ffmpeg]))->inspect();
        if (array_diff(['ssim', 'psnr'], $caps['filters'])) throw new \RuntimeException('SSIM and PSNR filters required.');
        $ref = $this->video($inspector->inspect($reference));
        $out = $this->video($inspector->inspect($rendition));
        $reference = realpath($reference);
        $rendition = realpath($rendition);
        $timeline = $this->timeline($reference, $ref);
        if ($timeline !== $this->timeline($rendition, $out)) throw new \UnexpectedValueException('Video frame timelines or formats differ.');
        [$format, $times, $end] = $timeline;
        $directory = sys_get_temp_dir().'/quality-'.bin2hex(random_bytes(16));
        if (!mkdir($directory, 0700)) throw new \RuntimeException('Cannot create private metric directory.');
        try {
            $reason = in_array('libvmaf', $caps['filters'], true) ? null : 'filter_missing';
            if (!$this->measure($directory, $rendition, $out['index'], $reference, $ref['index'], $reason ? null : $model)) {
                $reason = 'model_missing';
                $this->measure($directory, $rendition, $out['index'], $reference, $ref['index'], null);
            }
            $alignment = $this->alignment($directory.'/pairs.bin', count($times));
            $values = $this->scores($directory, count($times), !$reason);
            $vmaf = ['model' => $model, 'status' => $reason ? 'skipped' : 'measured', 'reason' => $reason];
            return ['ffmpeg' => $caps['version'], 'format' => $format, 'scaling' => 'none', 'alignment' => $alignment,
                'vmaf' => $vmaf, 'frames' => count($times), 'startUs' => $times[0], 'durationUs' => $end - $times[0],
                'segmentMs' => $segmentMs] + $this->summarize($times, $end, $segmentMs * 1000, $values);
        } finally {
            foreach (new \FilesystemIterator($directory) as $file) unlink($file->getPathname());
            rmdir($directory);
        }
    }

    private function video(array $info): array
    {
        $videos = array_values(array_filter($info['streams'], static fn ($s) => ($s['codec_type'] ?? '') === 'video'
            && empty($s['disposition']['attached_pic'])));
        if (count($videos) !== 1 || ($videos[0]['display']['rotation'] ?? null) !== 0
            || $videos[0]['sample_aspect_ratio'] !== '1:1' || ($videos[0]['pix_fmt'] ?? '') !== 'yuv420p') {
            throw new \UnexpectedValueException('Expected one unrotated square-pixel yuv420p video.');
        }
        return $videos[0];
    }

    /** Compare actual presentation timestamps, including origin and final frame duration, before any normalization. */
    private function timeline(string $path, array $stream): array
    {
        if (!preg_match('~^([1-9]\d*)/([1-9]\d*)$~D', $stream['time_base'] ?? '', $base)) {
            throw new \UnexpectedValueException('Unknown video time base.');
        }
        $tick = 1000000 * $base[1] / $base[2];
        $probe = new Process([$this->ffprobe, '-v', 'error', '-protocol_whitelist', 'file', '-select_streams', (string) $stream['index'],
            '-show_entries', 'frame=pts,duration,width,height,pix_fmt,interlaced_frame,sample_aspect_ratio,'.implode(',', self::COLORS),
            '-of', 'compact=p=0:nk=0', $path], null, null, null, $this->timeout);
        $probe->disableOutput();
        $data = '';
        $exit = $probe->run(static function ($type, $chunk) use (&$data) {
            if ($type !== Process::OUT || strlen($data) + strlen($chunk) > 8388608) throw new \UnexpectedValueException('Invalid or oversized frame probe.');
            $data .= $chunk;
        });
        if ($exit || !trim($data)) throw new \UnexpectedValueException('Frame probe failed.');
        $times = [];
        $end = $format = null;
        foreach (explode("\n", trim($data)) as $line) {
            if (trim($line) === '') continue;
            $frame = [];
            foreach (explode('|', trim($line)) as $item) {
                if (str_contains($item, '=')) {
                    [$key, $value] = explode('=', $item, 2);
                    $frame[$key] = $value;
                }
            }
            if (count($times) >= 18000 || !preg_match('/^-?\d+$/D', $frame['pts'] ?? '')
                || !preg_match('/^[1-9]\d*$/D', $frame['duration'] ?? '') || ($frame['interlaced_frame'] ?? '') !== '0'
                || ($frame['pix_fmt'] ?? '') !== 'yuv420p' || ($frame['sample_aspect_ratio'] ?? '') !== '1:1'
                || ($frame['width'] ?? '') != $stream['width'] || ($frame['height'] ?? '') != $stream['height']) {
                throw new \UnexpectedValueException('Unsupported frame or sample exceeds 18000 frames.');
            }
            $current = ['width' => $stream['width'], 'height' => $stream['height'], 'pixelFormat' => 'yuv420p'];
            foreach (self::COLORS as $key) {
                $current[$key] = $frame[$key] ?? 'unknown';
                if ($current[$key] === 'unknown') $current[$key] = $stream[$key] ?? 'unknown';
            }
            $format ??= $current;
            if ($format !== $current || in_array($current['color_transfer'], ['smpte2084', 'arib-std-b67'], true)) {
                throw new \UnexpectedValueException('Changing color or HDR is unsupported.');
            }
            $start = (int) round($frame['pts'] * $tick);
            if ($end !== null && $start !== $end) throw new \UnexpectedValueException('Discontinuous video timeline.');
            $times[] = $start;
            $end = (int) round(($frame['pts'] + $frame['duration']) * $tick);
            if ($end <= $start) throw new \UnexpectedValueException('Invalid frame duration.');
        }
        return [$format, $times, $end];
    }

    /** FFmpeg input zero is the distorted stream. Only the alignment branch downsamples. */
    private function measure(string $cwd, string $out, int $oi, string $ref, int $ri, ?string $model): bool
    {
        $graph = "[0:$oi]metadata=delete,settb=AVTB,setpts=PTS-STARTPTS,".($model ? 'split=3[d][dg][dv];' : 'split=2[d][dg];')
            ."[1:$ri]metadata=delete,settb=AVTB,setpts=PTS-STARTPTS,".($model ? 'split=4[s][p][rg][rv];' : 'split=3[s][p][rg];')
            .'[dg]scale=16:9:flags=area,format=gray[a];[rg]scale=16:9:flags=area,format=gray[b];[a][b]vstack[pairs];'
            .'[d][s]ssim=shortest=1:repeatlast=0[x];[x][p]psnr=shortest=1:repeatlast=0,metadata=print:file=metrics.txt[m]';
        if ($model) $graph .= ";[dv][rv]libvmaf=model=version=$model:log_fmt=csv:log_path=vmaf.csv:n_threads=2:shortest=1:repeatlast=0[v]";
        $process = new Process([$this->ffmpeg, '-nostdin', '-v', 'error', '-xerror', '-protocol_whitelist', 'file', '-i', $out,
            '-protocol_whitelist', 'file', '-i', $ref, '-filter_complex', $graph, '-map', '[m]', ...($model ? ['-map', '[v]'] : []),
            '-f', 'null', '-', '-map', '[pairs]', '-threads', '1', '-fps_mode', 'passthrough', '-f', 'rawvideo', 'pairs.bin'],
            $cwd, null, null, $this->timeout);
        $exit = $process->run();
        $error = $process->getErrorOutput();
        if ($model && $exit && str_contains($error, 'could not load libvmaf model with version: '.$model)) return false;
        if ($exit || $error !== '') throw new \RuntimeException('Video metric execution failed.');
        return true;
    }

    private function alignment(string $path, int $count): string
    {
        $pairs = file_get_contents($path);
        if (strlen($pairs) !== 288 * $count) throw new \UnexpectedValueException('Incomplete frame pairing.');
        $shifted = $moving = 0;
        for ($i = 0; $i < $count; ++$i) {
            $errors = [];
            for ($lag = max(-3, -$i); $lag <= min(3, $count - $i - 1); ++$lag) {
                $sum = 0;
                $a = $i * 288;
                $b = ($i + $lag) * 288 + 144;
                for ($j = 0; $j < 144; ++$j) $sum += abs(ord($pairs[$a + $j]) - ord($pairs[$b + $j]));
                $errors[$lag] = $sum / 144;
            }
            if ($errors[0] > 32) throw new \UnexpectedValueException('Frame content differs too much to pair.');
            if (max($errors) - min($errors) < 0.5) continue;
            ++$moving;
            if ($errors[0] > min($errors) * 1.25 + 0.25) ++$shifted;
        }
        if ($shifted > $moving * 0.4) throw new \UnexpectedValueException('Suspected frame shift.');
        return $moving ? 'neighbor_check' : 'inconclusive';
    }

    private function scores(string $directory, int $count, bool $vmaf): array
    {
        $values = ['ssim' => [], 'psnrDb' => []];
        $i = -1;
        foreach (new \SplFileObject($directory.'/metrics.txt') as $line) {
            if ($line === false) break;
            if (preg_match('/^frame:(\d+)/', $line, $m)) {
                if ((int) $m[1] !== ++$i) throw new \UnexpectedValueException('Invalid metric frame order.');
            } elseif (preg_match('/^lavfi\.(ssim\.All|psnr\.psnr_avg)=(\S+)/', $line, $m)) {
                $key = $m[1] === 'ssim.All' ? 'ssim' : 'psnrDb';
                if (count($values[$key]) !== $i) throw new \UnexpectedValueException('Missing or repeated metric.');
                $values[$key][] = $key === 'psnrDb' && $m[2] === 'inf' ? INF : self::number($m[2]);
            }
        }
        if ($vmaf) {
            $csv = fopen($directory.'/vmaf.csv', 'rb');
            if ($csv === false) throw new \RuntimeException('Unable to open VMAF metrics.');
            try {
                $header = fgetcsv($csv, 0, ',', '"', '');
                if ($header === false || $header[0] !== 'Frame'
                    || ($column = array_search('vmaf', $header, true)) === false) {
                    throw new \UnexpectedValueException('Invalid VMAF header.');
                }
                $values['vmaf'] = [];
                while (($row = fgetcsv($csv, 0, ',', '"', '')) !== false) {
                    if ($row === [null]) continue;
                    if ($row[0] !== (string) count($values['vmaf'])) throw new \UnexpectedValueException('Invalid VMAF frame order.');
                    $values['vmaf'][] = self::number($row[$column] ?? '');
                }
            } finally {
                fclose($csv);
            }
        }
        foreach ($values as $series) if (count($series) !== $count) throw new \UnexpectedValueException('Incomplete metrics.');
        return $values;
    }

    private static function number(string $value): float
    {
        if (!is_numeric($value) || !is_finite((float) $value)) throw new \UnexpectedValueException('Invalid metric value.');
        return (float) $value;
    }

    private function summarize(array $times, int $end, int $window, array $values): array
    {
        $segments = $overall = $segmentP05 = [];
        for ($i = 0; $i < count($times); $i = $next) {
            $startUs = intdiv($times[$i] - $times[0], $window) * $window;
            $endUs = min($startUs + $window, $end - $times[0]);
            $next = $i + 1;
            while (isset($times[$next]) && $times[$next] - $times[0] < $endUs) ++$next;
            $frames = $next - $i;
            $metrics = [];
            foreach ($values as $name => $series) $metrics[$name] = self::stats($name, array_slice($series, $i, $frames));
            $segments[] = compact('startUs', 'endUs', 'frames', 'metrics');
        }
        foreach ($values as $name => $series) {
            $overall[$name] = self::stats($name, $series);
            $means = array_map(static fn ($s) => $s['metrics'][$name]['mean'] === 'inf' ? INF : $s['metrics'][$name]['mean'], $segments);
            $segmentP05[$name] = self::p05($means);
        }
        return compact('overall', 'segmentP05', 'segments');
    }

    private static function stats(string $name, array $series): array
    {
        // Pool PSNR in the error domain; zero error has no finite decibel value.
        $sum = $name === 'psnrDb' ? array_sum(array_map(static fn ($db) => 10 ** (-$db / 10), $series)) : array_sum($series);
        $mean = $sum / count($series);
        if ($name === 'psnrDb') $mean = $mean == 0 ? 'inf' : -10 * log10($mean);
        return ['mean' => $mean, 'p05' => self::p05($series)];
    }

    private static function p05(array $series): float|string
    {
        sort($series, SORT_NUMERIC);
        $value = $series[intdiv(count($series) - 1, 20)];
        return $value === INF ? 'inf' : $value;
    }
}
