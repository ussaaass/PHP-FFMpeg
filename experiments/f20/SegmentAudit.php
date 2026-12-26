<?php

declare(strict_types=1);

namespace F20;

use FFMpeg\Format\Hls\Vod\Fmp4Timeline;
use Symfony\Component\Process\Process;

/** Fixed 25 fps F20 samples. Container order is independent of presentation order with B-frames. */
final class SegmentAudit
{
    public static function evaluate(int $frames, array $keys, array $segments, array $packets, array $idr,
        array $decoded, bool $hardware, int $gop = 80): array
    {
        if ($frames < 1 || $gop < 1) throw new \InvalidArgumentException('Expected positive frame and GOP counts.');
        foreach ([$keys, $segments, $packets, $idr, $decoded] as $items) {
            if (array_values($items) !== $items) throw new \UnexpectedValueException('invalid_segment_evidence');
        }
        foreach ($keys as $key) {
            if (!is_int($key) || $key < 0 || $key >= $frames) throw new \UnexpectedValueException('invalid_keyframe');
        }
        foreach ($segments as $length) {
            if (!is_int($length) || $length < 1 || $length > $frames) throw new \UnexpectedValueException('invalid_segment_length');
        }
        foreach ($packets as $packet) {
            if (!is_array($packet) || array_values($packet) !== $packet || count($packet) !== 3 || count(array_filter($packet, 'is_int')) !== 3) {
                throw new \UnexpectedValueException('invalid_packet');
            }
        }
        $expected = range(0, $frames - 1, $gop);
        $missing = array_values(array_diff($expected, $keys));
        $extra = array_values(array_diff($keys, $expected));
        $reasons = [];
        if (count($packets) !== $frames) $reasons[] = 'frame_count';
        if ($missing) $reasons[] = 'missing_keyframe';
        if (!in_array(0, $keys, true)) $reasons[] = 'first_frame_not_sync';
        $interval = 0;
        $last = 0;
        foreach ([...$keys, $frames] as $i => $key) {
            if (!is_int($key) || ($i && $key <= $last) || $key < 0) $reasons[] = 'invalid_keyframe_order';
            $interval = max($interval, $key - $last);
            $last = $key;
        }
        if ($interval > $gop) $reasons[] = 'gop_too_long';
        $lengths = array_map(static fn ($start) => min($gop, $frames - $start), $expected);
        if ($segments !== $lengths) $reasons[] = 'segment_duration';
        if (count($segments) !== count($expected)) $reasons[] = 'segment_count';
        if (end($segments) !== end($lengths)) $reasons[] = 'tail_duration';
        if ($idr !== array_fill(0, count($expected), true)) $reasons[] = 'missing_boundary_idr';
        if ($decoded !== $lengths) $reasons[] = 'independent_decode';
        $firstDts = $packets[0][1] ?? 1;
        if ($firstDts > 0 || ($hardware && $firstDts !== 0)) $reasons[] = 'dts_origin';
        $slots = [];
        $starts = [0];
        foreach ($segments as $length) $starts[] = end($starts) + $length;
        $segment = 0;
        foreach ($packets as $index => [$pts, $dts, $duration]) {
            if (isset($starts[$segment + 1]) && $index === $starts[$segment + 1]) ++$segment;
            if ($duration !== 1 || $dts !== $index + $firstDts || $dts > $pts) $reasons[] = 'packet_timing';
            if (!is_int($pts) || isset($slots[$pts]) || $pts < $starts[$segment] || $pts >= ($starts[$segment + 1] ?? 0)
                || ($hardware && $pts !== $index)) $reasons[] = 'presentation_order';
            if ($index === $starts[$segment] && ($pts !== $index || !in_array($pts, $keys, true))) $reasons[] = 'segment_start';
            $slots[$pts] = true;
        }
        $reasons = array_values(array_unique($reasons));
        return ['expectedFrames' => $frames, 'frames' => count($packets), 'expectedKeyframes' => $expected,
            'actualKeyframes' => $keys, 'keyframes' => $keys, 'missingKeyframes' => $missing, 'extraKeyframes' => $extra,
            'gop' => $gop, 'maxGopFrames' => $interval, 'strictGopMatched' => $keys === $expected,
            'segmentFrames' => $segments, 'segmentCount' => count($segments), 'boundaryIdr' => $idr,
            'segmentBoundariesMatched' => !$missing && $segments === $lengths && !in_array('segment_start', $reasons, true)
                && $idr === array_fill(0, count($expected), true),
            'independentlyDecodable' => $decoded === $lengths && $idr === array_fill(0, count($expected), true),
            'decodedFrames' => $decoded, 'reasons' => $reasons];
    }

    /** Use the actual joined-init object ranges. Never infer cuts from key flags. */
    public static function inspect(string $file, array $track, int $frames, bool $hardware, array &$evidence,
        ?callable $execute = null): array
    {
        $execute ??= static function (Process $process): void { $process->mustRun(); };
        $probe = new Process(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries',
            'stream=codec_name,time_base,duration:packet=pts,dts,duration,flags,size,pos', '-of', 'json', $file]);
        $execute($probe->setTimeout(3600));
        $video = json_decode($probe->getOutput(), true, 64, JSON_THROW_ON_ERROR);
        $stream = $video['streams'][0] ?? [];
        if (!in_array($stream['codec_name'] ?? null, ['h264', 'hevc'], true) || empty($video['packets'])
            || !preg_match('/^1\/(\d+)$/D', $stream['time_base'] ?? '', $timeBase)) throw new \UnexpectedValueException('video_track');
        $scale = $track['timescale'] ?? (int) $timeBase[1];
        if ($stream['time_base'] !== '1/'.$scale || $scale < 25 || $scale % 25) throw new \UnexpectedValueException('time_base');
        $step = intdiv($scale, 25);
        $hevc = $stream['codec_name'] === 'hevc';
        $packets = $keys = [];
        $bytes = 0;
        foreach ($video['packets'] as $i => $packet) {
            foreach (['pts', 'dts', 'duration', 'size', 'pos'] as $field) {
                if (!isset($packet[$field]) || !is_int($packet[$field]) && !ctype_digit((string) $packet[$field])) {
                    throw new \UnexpectedValueException('packet_fields');
                }
            }
            $bytes += $packet['size'];
            $pts = $packet['pts'] / $step;
            $packets[] = [$pts, $packet['dts'] / $step, $packet['duration'] / $step];
            if (!is_string($packet['flags'] ?? null)) throw new \UnexpectedValueException('packet_fields');
            if (str_contains($packet['flags'], 'K')) $keys[] = $pts;
        }
        sort($keys, SORT_NUMERIC);
        $evidence = ['expectedFrames' => $frames, 'frames' => count($packets), 'expectedKeyframes' => range(0, $frames - 1, 80),
            'actualKeyframes' => $keys, 'payloadBytes' => $bytes, 'payloadBps' => $bytes * 8 * 25 / $frames,
            'timeBase' => $stream['time_base'], 'seconds' => $stream['duration'] ?? null,
            'firstDts' => $video['packets'][0]['dts'] ?? null, 'lastDts' => $packet['dts'] ?? null];
        if (!$bytes || abs((float) $evidence['seconds'] - $frames / 25) > 0.000001) throw new \UnexpectedValueException('duration');
        $input = fopen($file, 'rb');
        if ($input === false) throw new \UnexpectedValueException('unreadable_video');
        try {
        $offsets = [];
        $init = self::range($input, $track['init'], $offsets);
        $parser = new Fmp4Timeline($init);
        $segments = $decoded = $idr = $spans = $sync = [];
        $cursor = $index = 0;
        $origin = $next = null;
        foreach ($track['segments'] as $i => $range) {
            $evidence['examiningSegment'] = $i;
            $fileStart = ftell($input);
            $data = self::range($input, $range, $offsets);
            $span = $parser->inspect($data, $cursor, $next);
            $origin ??= $span['presentationStartTicks'];
            if ($i === 0) $parser->checkPlaybackOrigin($origin);
            $next = $span['presentationEndTicks'];
            $cursor += $span['packetTicks'];
            $samples = $span['packets'];
            $segments[] = count($samples);
            $spans[] = $span;
            if ($span['timescale'] !== $scale || ($range['startTicks'] ?? $span['startTicks']) !== $span['startTicks']
                || ($range['durationTicks'] ?? $span['packetTicks']) !== $span['packetTicks'] || $span['packetTicks'] !== count($samples) * $step) {
                throw new \UnexpectedValueException('fragment_index');
            }
            $pos = strlen($data) - array_sum(array_column($samples, 3));
            foreach ($samples as $j => [$dts, $pts, $duration, $size, $key]) {
                $packet = $video['packets'][$index] ?? [];
                if (($packet['pos'] ?? null) != $fileStart + $pos || ($packet['size'] ?? null) != $size
                    || $packets[$index] !== [($pts - $origin) / $step, ($dts - $origin) / $step, $duration / $step]
                    || $key !== str_contains($packet['flags'], 'K')) throw new \UnexpectedValueException('fragment_packet');
                if ($key) {
                    Fmp4Timeline::checkIdr($data, $pos, $size, $hevc);
                    $sync[] = ($pts - $origin) / $step;
                }
                if (!$j) $idr[] = $key;
                ++$index;
                $pos += $size;
            }
            // A new decoder per fragment gets only the init and that fragment, never prior reference pictures.
            $decoder = new Process(['ffmpeg', '-nostdin', '-v', 'error', '-xerror', '-err_detect', 'explode',
                '-threads', '2', '-i', 'pipe:0', '-map', '0:v:0', '-fps_mode', 'passthrough', '-f', 'framemd5', 'pipe:1'],
                null, null, $init.$data, 120);
            $execute($decoder);
            $decoded[] = preg_match_all('/^0,.*[a-f0-9]{32}$/m', $decoder->getOutput());
        }
        if (ftell($input) !== filesize($file)) throw new \UnexpectedValueException('unindexed_data');
        } finally {
            fclose($input);
        }
        $parser->presentation($spans, $frames * $step);
        unset($evidence['examiningSegment']);
        $evidence += self::evaluate($frames, $keys, $segments, $packets, $idr, $decoded, $hardware);
        $evidence['idrFrames'] = $sync;
        $evidence['packetTiming'] = $packets;
        if ($sync !== $keys) $evidence['reasons'][] = 'sync_sample_mismatch';
        return $evidence;
    }

    /** For a retained controlled output without its in-memory index, reconstruct evidence from box extents. */
    public static function replay(string $file, int $frames, bool $hardware = true): array
    {
        $in = fopen($file, 'rb');
        $track = ['segments' => []];
        $end = filesize($file);
        while (ftell($in) < $end) {
            $offset = ftell($in);
            $pair = $offset ? ['moof', 'mdat'] : ['ftyp', 'moov'];
            foreach ($pair as $kind) {
                $header = fread($in, 8);
                if (strlen($header) !== 8 || substr($header, 4) !== $kind) throw new \UnexpectedValueException('box_order');
                $length = unpack('N', $header)[1];
                if ($length < 8 || $length > $end - ftell($in) + 8 || fseek($in, $length - 8, SEEK_CUR)) {
                    throw new \UnexpectedValueException('box_size');
                }
            }
            $range = ['offsetBytes' => $offset, 'lengthBytes' => ftell($in) - $offset];
            if (!$offset) {
                $track['init'] = $range;
                continue;
            }
            $track['segments'][] = $range;
        }
        fclose($in);
        // The independent replay has no manifest. The expected schedule still comes from the source.
        $evidence = [];
        return self::inspect($file, $track, $frames, $hardware, $evidence);
    }

    private static function range($stream, array $range, array &$offsets): string
    {
        $id = $range['objectId'] ?? 'replay';
        if ($range['offsetBytes'] !== ($offsets[$id] ?? 0) || $range['lengthBytes'] < 1 || $range['lengthBytes'] > 68157440) {
            throw new \UnexpectedValueException('invalid_range');
        }
        $offsets[$id] = $range['offsetBytes'] + $range['lengthBytes'];
        $bytes = stream_get_contents($stream, $range['lengthBytes']);
        if (strlen($bytes) !== $range['lengthBytes']) throw new \UnexpectedValueException('short_read');
        return $bytes;
    }
}
