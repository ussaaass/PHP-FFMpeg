<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Workflow;

use Symfony\Component\Process\Process;

/** @internal Decoded presentation coverage for the first video and optional first audio stream. */
final class WorkflowMediaCoverage
{
    // At most 8192 seconds and 500 video frames per second, with room for audio packetization.
    private const MAX_FRAMES = 5000000;
    private const TIMESTAMP_PRECISION = 0.000002;
    private const AAC_FRAME_SAMPLES = 1024;

    private float $period;
    private array $video;
    private ?array $audio;
    private ?int $sampleRate;
    private array $verified = [];

    public function __construct(private string $ffprobe, private WorkflowControl $control, string $source, array $streams)
    {
        $video = $audio = null;
        foreach ($streams as $stream) {
            if ($stream['codec_type'] === 'video') $video ??= $stream;
            if ($stream['codec_type'] === 'audio') $audio ??= $stream;
        }
        self::require($video !== null);
        $this->period = 1 / self::ratio($video['avg_frame_rate'] ?? '');
        $tick = self::ratio($video['time_base'] ?? '');
        $this->video = $this->scan($source, ['v:0'], $tick, null, 0)['video'];
        // MP4 edit lists can clip the final frame's declared duration. Exact decoded frame
        // count and presentation cadence are still required independently of the declaration.
        self::require(abs($this->video['end'] - $this->video['first'] - (float) $video['duration']) <= $this->period + $tick
            && $this->video['end'] - $this->video['first'] <= 8192 + $tick);
        $this->sampleRate = $audio === null ? null : (int) ($audio['sample_rate'] ?? 0);
        $this->audio = $audio === null ? null : $this->scan($source, ['a:0'], 0, $this->sampleRate, 0)['audio'];
    }

    public function rendition(string $playlist, array $times, Rendition $track): array
    {
        $media = $this->probe($playlist, ['-show_entries',
            'stream=codec_type,codec_name,width,height,start_time,avg_frame_rate,pix_fmt,sample_rate,channels,time_base']);
        self::require(is_array($media) && count($media) === ($this->audio === null ? 1 : 2)
            && ($media[0]['codec_name'] ?? null) === 'h264' && ($media[0]['codec_type'] ?? null) === 'video'
            && ($media[0]['width'] ?? null) === $track->width() && ($media[0]['height'] ?? null) === $track->height()
            && is_numeric($media[0]['start_time'] ?? null)
            && ($this->audio === null || (($media[1]['codec_name'] ?? null) === 'aac'
                && ($media[1]['codec_type'] ?? null) === 'audio' && ($media[1]['channels'] ?? 0) > 0)));
        $tick = self::ratio($media[0]['time_base'] ?? '');
        $rate = $this->audio === null ? null : (int) ($media[1]['sample_rate'] ?? 0);
        $decoded = $this->scan($playlist, [], $tick, $rate, count($times));
        $video = $decoded['video'];
        $span = $video['end'] - $video['first'];
        self::require($video['count'] === $this->video['count']
            && abs($span - $video['count'] * $this->period) <= 2 * $tick + self::TIMESTAMP_PRECISION
            && abs(array_sum($times) / 1000000 - $span) <= 2 * $tick + count($times) / 1000000 + self::TIMESTAMP_PRECISION);
        self::require(count($video['keys']) === count($times));
        // The HLS demuxer can report the container's first audio/DTS origin for video.
        // Anchor the same boundary check to the first displayed video frame instead.
        $boundary = $video['first'];
        foreach ($video['keys'] as $i => $pts) {
            // Preserve the existing HLS keyframe / playlist alignment requirement.
            self::require(abs($pts - $boundary) <= 0.05);
            $boundary += $times[$i] / 1000000;
        }
        if ($rate !== null) {
            $audio = $decoded['audio'];
            $padding = self::AAC_FRAME_SAMPLES / $rate;
            $rounding = self::AAC_FRAME_SAMPLES / $this->sampleRate + $padding;
            self::require(abs(($audio['end'] - $audio['first']) - ($this->audio['end'] - $this->audio['first'])) <= $rounding + self::TIMESTAMP_PRECISION);
            // HLS resets timestamps. Compare audio start and end relative to the first
            // displayed video frame, allowing AAC delay/padding and video clock rounding.
            foreach (['first', 'end'] as $edge) {
                self::require(abs(($audio[$edge] - $video['first']) - ($this->audio[$edge] - $this->video['first']))
                    <= $rounding + $this->period / 2 + $tick + self::TIMESTAMP_PRECISION);
            }
        }
        foreach ($media as &$stream) {
            unset($stream['time_base']);
            $stream['nb_read_frames'] = (string) $decoded[$stream['codec_type']]['count'];
        }
        $this->verified['v'.$track->id()->value()] = [
            'video' => self::summary($video), 'audio' => self::summary($decoded['audio'] ?? null, $rate),
        ];
        return [$media, $video['keys']];
    }

    private static function summary(?array $stats, ?int $rate = null): ?array
    {
        if ($stats === null) return null;
        $result = ['frames' => $stats['count'], 'first' => $stats['first'], 'end' => $stats['end']];
        return $rate === null ? $result : $result + ['rate' => $rate, 'samples' => $stats['samples']];
    }

    /** Only a complete pass of rendition() against this decoded source can issue coverage. */
    public function evidence(array $state, array $intent): array
    {
        self::require($this->verified && array_keys($this->verified) === array_keys($state['tracks']));
        $evidence = ['schema' => 'f24-coverage/1', 'source' => $state['identity']['source'],
            'period' => $this->period, 'video' => self::summary($this->video),
            'audio' => self::summary($this->audio, $this->sampleRate), 'tracks' => $this->verified];
        $evidence['binding'] = self::binding($state, $intent, $evidence);
        // Checkpoint reconciliation compares the decoded journal strictly (0.0 becomes 0).
        return json_decode(json_encode($evidence, JSON_THROW_ON_ERROR), true, 16, JSON_THROW_ON_ERROR);
    }

    /** Bind decoded statistics to the authenticated job, tools, plan, media inventories and publication. */
    public static function binding(array $state, array $intent, array $evidence): string
    {
        unset($intent['coverage'], $evidence['binding']);
        return hash('sha256', json_encode([$state['identity'], $state['tracks'], $intent, $evidence], JSON_THROW_ON_ERROR));
    }

    public function isSubHalfSecond(): bool
    {
        return $this->video['count'] * $this->period < 0.5;
    }

    /** FFmpeg can omit the master variant when it rounds the only segment to zero seconds. */
    public function shortVariant(string $init, Rendition $track, array $inventory): string
    {
        self::require($this->isSubHalfSecond() && count($inventory['times']) === 1);
        $stream = $this->probe($init, ['-select_streams', 'v:0', '-show_entries', 'stream=extradata', '-show_data'])[0] ?? [];
        self::require((bool) preg_match('/^\s*00000000: 01([a-f0-9]{2}) ([a-f0-9]{4}) /D', $stream['extradata'] ?? '', $match));
        $rate = (int) ceil($inventory['files'][2]['bytes'] * 8000000 / $inventory['times'][0]);
        return sprintf('#EXT-X-STREAM-INF:BANDWIDTH=%d,RESOLUTION=%dx%d,CODECS="avc1.%s%s"',
            $rate, $track->width(), $track->height(), $match[1], $match[2]);
    }

    private function probe(string $path, array $args): array
    {
        $process = new Process(array_merge([$this->ffprobe, '-v', 'error'], $args, ['-of', 'json', $path]));
        $output = '';
        $invalid = false;
        $this->control->stream($process, static function ($type, $chunk) use (&$output, &$invalid): void {
            if ($type === Process::ERR || strlen($output) + strlen($chunk) > 65536) $invalid = true;
            elseif (!$invalid) $output .= $chunk;
        });
        $streams = json_decode($output, true, 16)['streams'] ?? null;
        self::require(!$invalid && $process->isSuccessful() && is_array($streams));
        return $streams;
    }

    private function scan(string $path, array $selection, float $tick, ?int $rate, int $keys): array
    {
        self::require($rate === null || $rate > 0);
        $buffer = '';
        $stats = [];
        $invalid = false;
        $process = new Process(array_merge([$this->ffprobe, '-v', 'error'], $selection ? ['-select_streams', $selection[0]] : [],
            ['-show_entries', 'frame=media_type,key_frame,best_effort_timestamp_time,duration_time,pkt_duration_time,nb_samples',
                '-of', 'compact=p=0', $path]));
        $this->control->stream($process, function ($type, $chunk) use (&$buffer, &$stats, &$invalid, $tick, $rate, $keys): void {
            if ($invalid || $type === Process::ERR) {
                $invalid = true;
                return;
            }
            $lines = explode("\n", $buffer.$chunk);
            $buffer = array_pop($lines);
            if (strlen($buffer) > 512) {
                $invalid = true;
                return;
            }
            try {
                foreach ($lines as $line) {
                    if ($line !== '') $this->frame($stats, $line, $tick, $rate, $keys);
                }
            } catch (\RuntimeException $error) {
                // Never throw through Symfony's pipe callback while it is reaping a child.
                $invalid = true;
            }
        });
        self::require(!$invalid && $buffer === '' && $process->isSuccessful());
        if ($selection !== ['a:0']) self::require(isset($stats['video']));
        if ($rate !== null) self::require(isset($stats['audio']));
        return $stats;
    }

    private function frame(array &$stats, string $line, float $tick, ?int $rate, int $keys): void
    {
        self::require(strlen($line) <= 512);
        $fields = [];
        foreach (explode('|', $line) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) === 2) $fields[$pair[0]] = $pair[1];
        }
        $type = $fields['media_type'] ?? '';
        $timestamp = $fields['best_effort_timestamp_time'] ?? '';
        self::require(in_array($type, ['video', 'audio'], true) && is_numeric($timestamp));
        $pts = (float) $timestamp;
        $stats[$type] ??= ['first' => $pts, 'last' => null, 'end' => $pts, 'count' => 0, 'keys' => []];
        $entry = &$stats[$type];
        self::require(is_finite($pts) && $entry['count'] < self::MAX_FRAMES && ($entry['last'] === null || $pts > $entry['last']));
        if ($type === 'video') {
            $tolerance = min($this->period / 4, $tick + self::TIMESTAMP_PRECISION);
            self::require(abs($pts - $entry['first'] - $entry['count'] * $this->period) <= $tolerance);
            self::require($entry['last'] === null || abs($pts - $entry['end']) <= 2 * $tolerance);
            $declared = $fields['duration_time'] ?? $fields['pkt_duration_time'] ?? 'N/A';
            $duration = $declared === 'N/A' ? $this->period : (float) $declared;
            self::require($duration > 0 && $duration <= $this->period + $tolerance);
            if ($keys > 0 && ($fields['key_frame'] ?? '') === '1') {
                self::require(count($entry['keys']) < $keys);
                $entry['keys'][] = $pts;
            }
        } else {
            $samples = (int) ($fields['nb_samples'] ?? 0);
            self::require($rate !== null && $samples > 0);
            $entry['samples'] = ($entry['samples'] ?? 0) + $samples;
            $duration = $samples / $rate;
            self::require($entry['last'] === null || abs($pts - $entry['end']) <= 1 / $rate + self::TIMESTAMP_PRECISION);
        }
        $entry['last'] = $pts;
        $entry['end'] = $pts + $duration;
        ++$entry['count'];
    }

    private static function ratio($value): float
    {
        self::require(is_string($value) && (bool) preg_match('/^[1-9][0-9]*\/[1-9][0-9]*$/D', $value));
        [$num, $den] = explode('/', $value);
        return (float) $num / (float) $den;
    }

    private static function require(bool $ok): void
    {
        if (!$ok) throw new WorkflowMediaCoverageException('Workflow media coverage could not be verified.');
    }
}
