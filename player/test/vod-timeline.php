<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\Fmp4Timeline;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';

// Generated fixtures only. Read files before timing either path.
$tracks = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR)['tracks'];
$native = $reference = $units = $samples = 0;
foreach ($tracks as $track) {
    $id = $track['trackId'];
    $init = file_get_contents("$id.mp4");
    $started = hrtime(true);
    $timeline = new Fmp4Timeline($init);
    $native += hrtime(true) - $started;
    $fragments = [];
    $cursor = 0;
    foreach ($track['segments'] as $i => $segment) {
        $bytes = file_get_contents("$id-$i.m4s");
        $started = hrtime(true);
        $parsed = $timeline->inspect($bytes, $cursor);
        $native += hrtime(true) - $started;
        $fragments[] = $parsed;
        $started = hrtime(true);
        $probe = new Process(['ffprobe', '-v', 'error', '-show_entries',
            'stream=codec_tag_string,time_base:packet=dts,pts,duration,size,flags', '-of', 'json', 'pipe:0']);
        $probe->setInput($init.$bytes);
        $data = json_decode($probe->mustRun()->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        $reference += hrtime(true) - $started;
        $packets = array_map(static fn ($p) => [$p['dts'], $p['pts'], $p['duration'], (int) $p['size'],
            str_contains($p['flags'], 'K')], $data['packets']);
        if ($probe->getErrorOutput() !== '' || count($data['streams']) !== 1
            || $data['streams'][0]['codec_tag_string'] !== $parsed['codec']
            || $data['streams'][0]['time_base'] !== '1/'.$parsed['timescale']
            || $parsed['startTicks'] !== $segment['startTicks'] || $parsed['packetTicks'] !== $segment['packetTicks']
            || $parsed['packets'] !== $packets) {
            throw new RuntimeException("Timeline mismatch: $id segment $i");
        }
        ++$units;
        $samples += count($packets);
        $cursor += $parsed['packetTicks'];
    }
    $mapped = $timeline->presentation($fragments, $track['durationTicks'], $track['primingSamples'] ?? null);
    if ($mapped['paddingTicks'] !== ($track['paddingSamples'] ?? 0) || $mapped['endTicks'] !== $track['durationTicks']
        || array_column($mapped['segments'], 'presentationStartTicks') !== array_column($track['segments'], 'presentationStartTicks')
        || array_column($mapped['segments'], 'durationTicks') !== array_column($track['segments'], 'durationTicks')) {
        throw new RuntimeException("Presentation mismatch: $id");
    }
    if ($id === 'video') {
        $edit = strpos($init, 'elst');
        if ($edit === false) throw new RuntimeException('Expected HLS edit fixture.');
        try {
            $changed = new Fmp4Timeline(substr_replace($init, pack('N', 1), $edit + 16, 4));
            $changed->presentation($fragments, $track['durationTicks']);
            throw new RuntimeException('Conflicting edit origin accepted.');
        } catch (UnexpectedValueException $error) {
            echo "Conflicting edit origin rejected\n";
        }
    }
    echo "$id: $cursor ticks\n";
}
if (count($tracks) !== 6 || $units !== 26 || $samples !== 2199) throw new RuntimeException('Incomplete timeline comparison.');
printf("%d tracks, %d fragments, %d packets; PHP %.3f ms, FFprobe %.3f ms\n",
    count($tracks), $units, $samples, $native / 1e6, $reference / 1e6);

foreach (['avc1', 'hvc1'] as $codec) {
    compareEdits($codec, 12800, false);
    compareEdits($codec, 12800, true);
    foreach ([false, true] as $signed) {
        foreach ([false, true] as $fractional) compareReordering($codec, $signed, $fractional);
    }
}
foreach ([48000, 44100] as $rate) compareEdits('mp4a', $rate, false);

function compareEdits(string $codec, int $scale, bool $delayed): void
{
    $audio = $codec === 'mp4a';
    $args = $audio ? ['-i', "sine=sample_rate=$scale", '-t', '3.56', '-c:a', 'aac', '-frag_duration', '3200000']
        : ['-i', 'testsrc2=size=320x180:rate=25', '-fps_mode', 'passthrough', '-frames:v', '89', '-c:v',
            $codec === 'avc1' ? 'libx264' : 'libx265', '-tag:v', $codec, '-bf', '2', '-g', '80', '-video_track_timescale', (string) $scale];
    if ($codec === 'hvc1') array_push($args, '-x265-params', 'open-gop=0:scenecut=0:log-level=error');
    $encoder = new Process(['ffmpeg', '-nostdin', '-v', 'error', '-itsoffset', $delayed ? '0.2' : '0', '-f', 'lavfi', ...$args,
        '-movflags', '+delay_moov+default_base_moof+frag_keyframe+skip_trailer', '-f', 'mp4', 'pipe:1']);
    $bytes = $encoder->mustRun()->getOutput();
    $cursor = $offset = 0;
    $end = null;
    $fragments = [];
    while ($offset < strlen($bytes)) {
        $start = $offset;
        foreach ($start ? ['moof', 'mdat'] : ['ftyp', 'moov'] as $type) {
            if (substr($bytes, $offset + 4, 4) !== $type) throw new RuntimeException("Expected $type");
            $offset += unpack('N', $bytes, $offset)[1];
        }
        $unit = substr($bytes, $start, $offset - $start);
        if (!$start) {
            $elst = strpos($unit, 'elst');
            if (!$elst || unpack('N', $unit, $elst + ($delayed ? 28 : 16))[1] !== 1024) throw new RuntimeException('Missing media edit');
            $timeline = new Fmp4Timeline($unit);
            continue;
        }
        $parsed = $timeline->inspect($unit, $cursor, $end);
        $fragments[] = $parsed;
        $end = $parsed['presentationEndTicks'];
        $cursor += $parsed['packetTicks'];
    }
    $duration = intdiv(356 * $scale, 100);
    $delay = $delayed ? intdiv($scale, 5) : 0;
    $result = $timeline->presentation($fragments, $duration, $audio ? 1024 : null);
    if (count($fragments) !== 2 || $result['delayTicks'] !== $delay || $result['mediaOriginTicks'] !== 1024
        || $result['paddingTicks'] !== ($audio ? (1024 - $duration % 1024) % 1024 : 0)
        || $result['segments'][0]['presentationStartTicks'] !== $delay || $result['endTicks'] !== $duration + $delay
        || array_sum(array_column($result['segments'], 'durationTicks')) !== $duration
        || $result['segments'][0]['durationTicks'] !== $fragments[0]['packetTicks'] - ($audio ? 1024 : 0)) {
        throw new RuntimeException("Invalid edit mapping for $codec");
    }
    echo "$codec scale $scale: delay $delay, duration $duration, padding {$result['paddingTicks']}\n";
}

function compareReordering(string $codec, bool $signed, bool $fractional): void
{
    $scale = $fractional ? 30000 : 12800;
    $rate = $fractional ? '30000/1001' : '25';
    $frame = $fractional ? 1001 : 512;
    $gop = $fractional ? 60 : 80;
    $frames = 2 * $gop + 9;
    $options = $codec === 'avc1' ? ['-c:v', 'libx264', '-x264-params', 'open-gop=0:scenecut=0:b-adapt=0']
        : ['-c:v', 'libx265', '-tag:v', 'hvc1', '-x265-params', 'open-gop=0:scenecut=0:b-adapt=0:log-level=error'];
    $flags = '+empty_moov+default_base_moof+frag_keyframe+skip_trailer'.($signed ? '+negative_cts_offsets' : '');
    $encoder = new Process(['ffmpeg', '-nostdin', '-v', 'error', '-f', 'lavfi', '-i', "testsrc2=size=320x180:rate=$rate",
        '-frames:v', (string) $frames, ...$options, '-bf', '2', '-g', (string) $gop, '-video_track_timescale', (string) $scale,
        '-movflags', $flags, '-f', 'mp4', 'pipe:1']);
    $bytes = $encoder->mustRun()->getOutput();
    $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'packet=dts,pts,duration,size,flags', '-of', 'json', 'pipe:0']);
    $probe->setInput($bytes);
    $reference = json_decode($probe->mustRun()->getOutput(), true, 16, JSON_THROW_ON_ERROR)['packets'];
    $offset = $cursor = $index = 0;
    $end = $signed ? 0 : null;
    $shift = null;
    $negative = $reordered = false;
    $fragments = [];
    foreach ([0, $gop, $gop, 9] as $count) {
        $start = $offset;
        foreach ($count ? ['moof', 'mdat'] : ['ftyp', 'moov'] as $type) {
            if (substr($bytes, $offset + 4, 4) !== $type) throw new RuntimeException("Expected $type");
            $offset += unpack('N', $bytes, $offset)[1];
        }
        $unit = substr($bytes, $start, $offset - $start);
        if (!$count) {
            $timeline = new Fmp4Timeline($unit);
            continue;
        }
        $parsed = $timeline->inspect($unit, $cursor, $end);
        $fragments[] = $parsed;
        $end = $parsed['presentationEndTicks'];
        if ($parsed['codec'] !== $codec || $parsed['timescale'] !== $scale || $parsed['packetTicks'] !== $frame * $count
            || count($parsed['packets']) !== $count) throw new RuntimeException('Incorrect reordered fragment');
        $cursor += $parsed['packetTicks'];
        foreach ($parsed['packets'] as [$dts, $pts, $duration, $size, $key]) {
            $p = $reference[$index++];
            $shift ??= $p['pts'] - $pts;
            $negative = $negative || $pts < $dts;
            $reordered = $reordered || (isset($previous) && $pts < $previous);
            $previous = $pts;
            if ([$dts, $pts + $shift, $duration, $size, $key] !== [$p['dts'], $p['pts'], $p['duration'], (int) $p['size'], str_contains($p['flags'], 'K')]) {
                throw new RuntimeException("$codec packet $index mismatch");
            }
        }
    }
    $mapped = $timeline->presentation($fragments, $frames * $frame);
    if (array_column($mapped['segments'], 'presentationStartTicks') !== [0, $gop * $frame, 2 * $gop * $frame]
        || $mapped['endTicks'] !== $frames * $frame) throw new RuntimeException('Incorrect normalized frame positions');
    if (!$reordered || $negative !== $signed || $shift < 0 || $shift % $frame !== 0 || (!$signed && $shift !== 0) || $offset !== strlen($bytes)
        || count($reference) !== $frames || $probe->getErrorOutput() !== '') throw new RuntimeException('Invalid reorder fixture');
    printf("%s %s trun v%d: %d frames, raw presentation [%d,%d), FFprobe PTS shift %d ticks\n",
        $codec, $rate, (int) $signed, $frames, $end - $cursor, $end, $shift);
}
