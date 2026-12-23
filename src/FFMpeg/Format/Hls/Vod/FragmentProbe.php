<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use Symfony\Component\Process\Process;

/** @internal Controlled FFmpeg fMP4 only: one stream, continuous timestamps, no reordering. */
final class FragmentProbe
{
    public function __construct(private string $binary) {}

    /** Bound the unconsumed suffix copied by Process after a partial stdin write. */
    private function input(string $init, string $bytes): \Generator
    {
        foreach ([$init, $bytes] as $part) {
            for ($offset = 0; $offset < strlen($part); $offset += 65536) {
                yield substr($part, $offset, 65536);
            }
        }
    }

    public function check(string $bytes, array $track, ?int $start, ?int $ticks, bool $propertiesOnly = false, string $init = ''): int
    {
        $process = new Process([$this->binary, '-v', 'error', '-show_entries',
            'stream=codec_name,codec_tag_string,time_base,width,height,channels,sample_rate,profile:packet=pts,dts,duration,flags',
            '-of', 'json', 'pipe:0']);
        $process->setInput($this->input($init, $bytes));
        $process->setTimeout(30);
        if ($process->run() !== 0 || $process->getErrorOutput() !== '') {
            throw new \UnexpectedValueException('FFprobe rejected the fMP4 unit.');
        }
        $result = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        $stream = $result['streams'][0] ?? [];
        $audio = $track['codec'] === 'mp4a.40.2';
        if (count($result['streams'] ?? []) !== 1 || ($stream['time_base'] ?? '') !== '1/'.$track['timescale']
            || ($stream['codec_tag_string'] ?? '') !== substr($track['codec'], 0, 4)) {
            throw new \UnexpectedValueException('Track codec or timebase mismatch.');
        }
        if ($start === null) {
            if (!empty($result['packets'])) {
                throw new \UnexpectedValueException('Init contains media.');
            }
            return 0;
        }
        if ($audio ? (($stream['profile'] ?? '') !== 'LC' || (int) ($stream['sample_rate'] ?? 0) !== $track['timescale']
            || ($stream['channels'] ?? 0) !== $track['channels'])
            : (($stream['width'] ?? 0).'x'.($stream['height'] ?? 0) !== $track['resolution'])) {
            throw new \UnexpectedValueException('Rendition properties mismatch.');
        }
        $cursor = $start;
        $packets = $result['packets'] ?? [];
        if (!str_contains($packets[0]['flags'] ?? '', 'K')) {
            throw new \UnexpectedValueException('Missing random access point.');
        }
        if ($propertiesOnly) return 0;
        // Older FFprobe can omit the first AAC duration and report a full frame for a short tail.
        $samples = null;
        if ($audio && $ticks === null && !isset($packets[0]['duration'])) {
            $samples = (new Fmp4Timeline($init))->inspect($bytes, $start)['packets'];
            if (count($samples) !== count($packets)) {
                throw new \UnexpectedValueException('AAC packet count mismatch.');
            }
        }
        foreach ($packets as $i => $packet) {
            if ($samples !== null) {
                $duration = $samples[$i][2];
                if (($packet['duration'] ?? null) !== $duration && !($i === 0 && !isset($packet['duration']))
                    && !($i === count($packets) - 1 && $duration < 1024 && ($packet['duration'] ?? null) === 1024)) {
                    throw new \UnexpectedValueException('AAC packet duration mismatch.');
                }
                $packet['duration'] = $duration;
            }
            if (($packet['pts'] ?? null) !== $cursor || ($packet['dts'] ?? null) !== $cursor
                || !is_int($packet['duration'] ?? null) || $packet['duration'] < 1
                || $packet['duration'] > ReleasePlan::MAX_SAFE - $cursor) {
                throw new \UnexpectedValueException('Reordered, discontinuous or untimed packets.');
            }
            $cursor += $packet['duration'];
        }
        if ($ticks !== null && $cursor - $start !== $ticks) {
            throw new \UnexpectedValueException('Packet span mismatch.');
        }
        return $cursor - $start;
    }
}
