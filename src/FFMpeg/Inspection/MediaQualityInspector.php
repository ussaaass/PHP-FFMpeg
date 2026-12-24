<?php

declare(strict_types=1);

namespace FFMpeg\Inspection;

use Symfony\Component\Process\Process;

/** Full local scan. Content observations are advisory, never publication decisions. */
final class MediaQualityInspector
{
    public function __construct(private string $ffprobe = 'ffprobe', private string $ffmpeg = 'ffmpeg', private float $timeout = 3600)
    {
    }

    public function inspect(string $path, ?float $expectedSeconds = null, float $toleranceSeconds = 0.5): array
    {
        if (($expectedSeconds !== null && (!is_finite($expectedSeconds) || $expectedSeconds <= 0))
            || !is_finite($toleranceSeconds) || $toleranceSeconds < 0) {
            throw new \InvalidArgumentException('Invalid expected duration or tolerance.');
        }
        $report = ['status' => 'incomplete', 'durationSeconds' => null, 'durationMismatch' => null,
            'failures' => [], 'streams' => []];
        try {
            $info = (new MediaInspector($this->ffprobe, $this->ffmpeg, $this->timeout))->inspect($path);
        } catch (\UnexpectedValueException | \JsonException $error) {
            $report['failures'][] = 'probe';
            return $report;
        }
        $path = realpath($path);
        $duration = $info['format']['duration'] ?? null;
        if (is_numeric($duration) && is_finite((float) $duration) && $duration > 0) {
            $report['durationSeconds'] = (float) $duration;
            if ($expectedSeconds !== null) $report['durationMismatch'] = abs($duration - $expectedSeconds) > $toleranceSeconds;
        } elseif ($expectedSeconds !== null) {
            $report['failures'][] = 'duration_unknown';
        }
        foreach ($info['streams'] as $stream) {
            if (!in_array($stream['codec_type'] ?? '', ['video', 'audio'], true) || !empty($stream['disposition']['attached_pic'])) continue;
            $id = $stream['index'];
            $report['streams'][$id] = ['index' => $id, 'type' => $stream['codec_type'], 'durationSeconds' => $stream['durationSeconds'],
                'packets' => 0, 'corruptPackets' => 0, 'backwardDts' => 0, 'decoded' => false];
            if ($stream['codec_type'] === 'video') {
                $report['streams'][$id] += ['fieldOrder' => $stream['field_order'] ?? null,
                    'width' => $stream['width'] ?? null, 'height' => $stream['height'] ?? null];
            }
        }
        if (!$report['streams']) {
            $report['failures'][] = 'no_audio_or_video';
            return $report;
        }
        $previous = [];
        $scanned = $this->lines([$this->ffprobe, '-v', 'error', '-protocol_whitelist', 'file', '-show_entries',
            'packet=stream_index,dts,flags', '-of', 'compact=p=0:nk=0', $path],
            static function (string $line) use (&$report, &$previous): bool {
                if (!preg_match('/^stream_index=(\d+)\|dts=(-?\d+|N\/A)\|flags=([KCD_Td]+)(?:\||$)/', $line, $m)) return false;
                $id = (int) $m[1];
                if (!isset($report['streams'][$id])) return true;
                $track = &$report['streams'][$id];
                ++$track['packets'];
                if (str_contains($m[3], 'C')) ++$track['corruptPackets'];
                // DTS is in decode order; B-frame presentation order is not a discontinuity.
                if ($m[2] !== 'N/A') {
                    if (isset($previous[$id]) && (int) $m[2] < $previous[$id]) ++$track['backwardDts'];
                    $previous[$id] = (int) $m[2];
                }
                return true;
            });
        if (!$scanned) $report['failures'][] = 'packet_scan';
        $corrupt = false;
        foreach ($report['streams'] as $id => &$track) {
            if (!$track['packets']) $report['failures'][] = "no_packets:$id";
            if ($track['corruptPackets']) $corrupt = true;
            if (!$this->decode($path, $track)) $report['failures'][] = "decode_or_filter:$id";
        }
        unset($track);
        $report['status'] = $corrupt ? 'blocked' : ($report['failures'] ? 'incomplete' : 'complete');
        $report['streams'] = array_values($report['streams']);
        return $report;
    }

    private function decode(string $path, array &$track): bool
    {
        $video = $track['type'] === 'video';
        // Clear input tags before consuming filter metadata. Disable automatic rotation for coded-frame crop dimensions.
        $filter = $video
            ? 'metadata=delete,setpts=PTS-STARTPTS,idet,cropdetect=reset=1:round=2,blackdetect=d=0,freezedetect=d=1,metadata=print:file=-'
            : 'ametadata=delete,asetpts=PTS-STARTPTS,silencedetect=n=-60dB:d=1,aformat=sample_fmts=flt,'
                .'astats=metadata=1:reset=1:measure_perchannel=none:measure_overall=Peak_level,ametadata=print:file=-';
        $counts = $video ? ['borderFrames' => 0, 'idetInterlacedCandidates' => 0] : ['possibleClippingFrames' => 0];
        $intervals = $video ? ['black' => [], 'freeze' => []] : ['silence' => []];
        $open = [];
        $frames = 0;
        $measurements = 0;
        $crop = [];
        $ok = $this->lines([$this->ffmpeg, '-nostdin', '-v', 'error', '-xerror', '-protocol_whitelist', 'file',
            '-noautorotate', '-i', $path, '-map', '0:'.$track['index'], $video ? '-vf' : '-af', $filter, '-f', 'null', '-'],
            static function (string $line) use (&$frames, &$measurements, &$intervals, &$open, &$counts, &$crop, $track, $video): bool {
                if (str_starts_with($line, 'frame:')) {
                    ++$frames;
                    $crop = [];
                    return true;
                }
                if (preg_match('/^lavfi\.(?:freezedetect\.)?(black|freeze|silence)_(start|end)=(.+)$/', $line, $m)) {
                    [, $kind, $edge, $value] = $m;
                    if (!isset($intervals[$kind]) || !is_numeric($value) || !is_finite((float) $value)) return false;
                    $time = max(0.0, (float) $value);
                    if ($edge === 'start') {
                        $open[$kind] = $time;
                    } elseif (isset($open[$kind])) {
                        if ($time - $open[$kind] >= 1.0 - 1e-6) $intervals[$kind][] = ['start' => $open[$kind], 'end' => $time];
                        unset($open[$kind]);
                    }
                } elseif (preg_match('/^lavfi\.cropdetect\.([xywh])=(-?\d+)$/', $line, $m)) {
                    $crop[$m[1]] = (int) $m[2];
                    if (count($crop) === 4 && $crop['w'] > 0 && $crop['h'] > 0
                        && max($crop['x'], $crop['y'], $track['width'] - $crop['w'] - $crop['x'],
                            $track['height'] - $crop['h'] - $crop['y']) >= 4) ++$counts['borderFrames'];
                } elseif ($video && preg_match('/^lavfi\.idet\.multiple\.current_frame=(tff|bff|progressive|undetermined)$/', $line, $m)) {
                    ++$measurements;
                    if ($m[1] === 'tff' || $m[1] === 'bff') ++$counts['idetInterlacedCandidates'];
                } elseif (!$video && preg_match('/^lavfi\.astats\.Overall\.Peak_level=(.+)$/', $line, $m)) {
                    ++$measurements;
                    if ($m[1] === '-inf') return true;
                    if (!is_numeric($m[1]) || !is_finite((float) $m[1])) return false;
                    if ((float) $m[1] >= -0.001) ++$counts['possibleClippingFrames'];
                }
                return str_starts_with($line, 'lavfi.');
            });
        if (!$ok || !$frames || $measurements !== $frames) return false;
        foreach ($open as $kind => $start) {
            $end = $track['durationSeconds'];
            if ($end !== null && $end <= $start) $end = null;
            if ($end === null || $end - $start >= 1.0 - 1e-6) $intervals[$kind][] = compact('start', 'end');
        }
        $track['decoded'] = true;
        $track['frames'] = $frames;
        $track['intervals'] = $intervals;
        $track += $counts;
        return true;
    }

    /** Consume only complete lines and never retain process output or include it in reports. */
    private function lines(array $args, callable $consume): bool
    {
        $process = new Process($args, null, null, null, $this->timeout);
        $process->disableOutput();
        $pending = '';
        $valid = true;
        $exit = $process->run(static function ($type, $chunk) use (&$pending, &$valid, $consume) {
            if ($type !== Process::OUT) { $valid = false; return; }
            $lines = explode("\n", $pending.$chunk);
            $pending = array_pop($lines);
            if (strlen($pending) > 4096) { $valid = false; $pending = ''; }
            foreach ($lines as $line) {
                $line = rtrim($line, "\r");
                if ($line !== '' && !$consume($line)) $valid = false;
            }
        });
        return $exit === 0 && $valid && $pending === '';
    }
}
