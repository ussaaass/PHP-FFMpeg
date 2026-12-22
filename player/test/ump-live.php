<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\KeyMaterial;
use FFMpeg\Format\Hls\Vod\{ClosedUnit, FragmentedMp4Encoder, PackagingSession, PlaylistRenderer, ReleasePlan, VodPackager};
use PHPFFMpegExamples\Vod\{MultipartSink, MultipartTransport};
use FFMpeg\Format\Hls\Vod\{TranscodePlan, VodTranscoder};

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/../../examples/vod/MultipartSink.php';

// A private pipe carries commands and receipts. At most two outstanding part files.
function request(string $op, array $args = []): array
{
    echo json_encode([$op, $args], JSON_THROW_ON_ERROR)."\n";
    $line = fgets(STDIN);
    if ($line === false) {
        $reason = stream_get_meta_data(STDIN)['timed_out'] ? 'timeout' : 'closed input';
        throw new RuntimeException("Transport $reason during $op.");
    }
    $reply = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($reply)) throw new RuntimeException('Transport failed.');
    return $reply;
}

$transport = new class implements MultipartTransport {
    private int $id = 0;
    public function begin(string $objectId): void { request('begin', [$objectId]); }
    public function submit(string $objectId, int $part, string $bytes): Closure
    {
        $id = ++$this->id;
        if (file_put_contents("part-$id", $bytes) !== strlen($bytes)) throw new RuntimeException('Short staging write.');
        request('submit', [$objectId, $part, $id]);
        return static function () use ($id) {
            request('wait', [$id]);
            unlink("part-$id");
        };
    }
    public function complete(string $objectId): array { return request('complete', [$objectId]); }
    public function abort(): void { request('abort'); }
};
$mode = $argv[1] ?? '';
if ($mode === 'reattach') {
    $sink = new MultipartSink($transport);
    [$id, $digest] = request('attach');
    $sink->resume($id, [1 => $digest]);
    $bytes = file_get_contents('spool');
    $sink->write($id, 0, $bytes);
    $sink->seal($id);
    $receipt = $sink->receipts()[$id];
    if ($receipt !== ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]) throw new RuntimeException('Bad replay receipt.');
    request('release', [$id]);
    return;
}
if ($mode === 'hd') {
    // Node can expose stdin as a socket. A full remote SHA-256 readback may take over a minute.
    if (str_contains(stream_get_meta_data(STDIN)['stream_type'], 'socket') && !stream_set_timeout(STDIN, 600)) {
        throw new RuntimeException('Cannot set HD receipt timeout.');
    }
    $height = (int) $argv[2];
    $test = $argv[3] ?? '';
    $codec = $argv[4] ?? 'h264';
    $play = $test !== '';
    $ladder = $test === 'abr';
    $plan = TranscodePlan::create('live')->source('source.mp4')->segmentDuration(3.2)
        ->video('video', $codec, $height, $height === 1080 ? 5000000 : 16000000, copy: true);
    if ($play && $test !== 'soak') $plan->video('low', $codec, 360, 700000);
    if ($ladder) $plan->video('mid', $codec, 720, 2500000)->video('high', $codec, 1080, 5000000);
    $plan->audio('en', 1, 'en', true, channels: 1, copy: true)->singleFile()->joinInit();
    $sink = new MultipartSink($transport, partBytes: 16777216);
    $key = new KeyMaterial(random_bytes(32));
    $waits = 0;
    $result = (new VodTranscoder())->runExperimentalProtected($plan, $sink, $key, revision: 2,
        wait: static function () use ($sink, &$waits) { ++$waits; $sink->waitOne(); });
    $playback = [];
    if ($play) {
        $renderer = new PlaylistRenderer(measuredBandwidth: true);
        $selection = $test === 'soak' ? ['video', 'en'] : ($ladder ? ['low', 'mid', 'high', 'video', 'en'] : ['low', 'video', 'en']);
        $playback['video'] = $renderer->render($result['index'], $selection, static fn ($kind, $id) => "/$kind/$id?epoch=2");
        $playback['timing'] = $renderer->aacTiming($result['index'], $selection);
    }
    request('release', $playback + ['index' => $result['index'], 'key' => base64_encode($key->bytes()),
        'descriptorRef' => $result['descriptorRef'], 'revision' => $result['descriptorRevision'],
        'peak' => $result['peakStagingBytes'], 'waits' => $waits, 'phpPeakBytes' => memory_get_peak_usage(true)]);
    return;
}
$concurrent = in_array($mode, ['pipes', 'pipe-cancel'], true);
$dual = $concurrent || in_array($mode, ['lost', 'retry'], true);
$sink = new MultipartSink($transport, concurrency: $dual ? 1 : 2);
$audio = request('tracks');
$tracks = ['video' => ['codec' => 'avc1.42c028', 'timescale' => 12800, 'resolution' => '1920x1080', 'bandwidth' => 20000000]];
if ($dual) $tracks['low'] = ['codec' => 'avc1.42c028', 'timescale' => 12800, 'resolution' => '640x360', 'bandwidth' => 2200000];
$renditions = array_keys($tracks);
foreach ($audio as $id => $track) {
    $tracks[$id] = ['codec' => 'mp4a.40.2', 'channels' => 1, 'timescale' => 48000, 'language' => $id,
        'name' => strtoupper($id), 'default' => $id === 'zh', 'bandwidth' => 128000];
}
$key = new KeyMaterial(random_bytes(32));
$session = (new VodPackager(nativeTiming: $concurrent))->openExperimentalProtected(new ReleasePlan('live', $tracks, 'single', true),
    $sink, $key, ['title' => '中文'], 2);
$unit = static fn ($file) => new ClosedUnit($file, filesize($file));
$push = static function ($id, $i, $start, $ticks) use ($unit, $session, $sink, $dual) {
    $path = "$id-$i.m4s";
    $segment = $unit($path);
    while (($status = $session->pushSegment($id, 70000 + $i, $segment, $start, $ticks)) === PackagingSession::WOULD_BLOCK) {
        if ($dual) request('blocked', [$id, $i]);
        $sink->waitOne();
    }
    // Only remove the fixture's own closed file or hard link after ownership transfer.
    if ($status !== PackagingSession::ACCEPTED || !unlink($path)) throw new RuntimeException('Segment not released.');
};
$encoder = null;
$directory = static function () use (&$encoder, $renditions, $tracks, $dual, $session, $unit, $push, $sink, $mode, $audio): ?int {
    $command = ['ffmpeg', '-nostdin', '-v', 'error', '-y', '-re', '-f', 'lavfi', '-i', 'testsrc2=size=1920x1080:rate=25'];
    foreach ($renditions as $id) {
        $rate = $id === 'video' ? '18M' : '2M';
        array_push($command, '-map', '0:v', '-s', $tracks[$id]['resolution'], '-t', '10.36', '-c:v', 'libx264',
            '-preset', 'ultrafast', '-profile:v', 'baseline', '-level', '4.0', '-b:v', $rate, '-minrate', $rate,
            '-maxrate', $rate, '-bufsize', $rate, '-x264-params', 'nal-hrd=cbr', '-g', '80', '-sc_threshold', '0',
            '-f', 'hls', '-hls_playlist_type', 'vod', '-hls_flags', 'temp_file', '-hls_time', '3.2',
            '-hls_segment_type', 'fmp4', '-hls_fmp4_init_filename', "$id.mp4", '-hls_segment_filename', "$id-%d.m4s", "$id.m3u8");
    }
    $encoder = proc_open($command, [1 => ['file', '/dev/null', 'w']], $pipes);
    $deadline = microtime(true) + 35;
    foreach ([40960, 40960, 40960, 9728] as $i => $ticks) {
        $closed = static fn () => is_file("video-$i.m4s") && (!$dual || is_file("low-$i.m4s"));
        while (!$closed()) {
            if (microtime(true) > $deadline || !proc_get_status($encoder)['running']) {
                if ($closed()) break;
                throw new RuntimeException('Missing closed segment.');
            }
            usleep(20000);
        }
        if (!$i) foreach ($tracks as $id => $_) $session->pushInit($id, $unit("$id.mp4"));
        $push('video', $i, $i * 40960, $ticks);
        if (!$i) {
            $sink->waitOne();
            if (!proc_get_status($encoder)['running']) throw new RuntimeException('Late upload.');
            request('early');
            if ($mode === 'cancel') {
                $session->abort();
                return null;
            }
        }
        if ($dual) {
            try {
                $push('low', $i, $i * 40960, $ticks);
            } catch (RuntimeException $error) {
                if ($mode !== 'lost' || $i !== 1 || $error->getMessage() !== 'Transport failed.') throw $error;
                $session->abort();
                request('rejected');
                return null;
            }
        }
        foreach ($audio as $id => $track) {
            $s = $track['segments'][$i];
            $push($id, $i, $s['startTicks'], $s['packetTicks']);
        }
    }
    $exit = proc_close($encoder);
    foreach ($renditions as $id) {
        $playlist = file_get_contents("$id.m3u8");
        if (!str_contains($playlist, '#EXT-X-ENDLIST')) throw new RuntimeException('Incomplete video playlist.');
        preg_match_all('/^#EXTINF:([\d.]+),/m', $playlist, $matches);
        $session->finishTrack($id, array_map(static fn ($s) => (int) round((float) $s * 12800), $matches[1]), 132608);
    }
    foreach ($audio as $id => $track) {
        $session->finishTrack($id, array_column($track['segments'], 'playlistTicks'), $track['durationTicks'],
            $track['primingSamples'], 'decoded-control');
    }
    return $exit;
};
try {
    $peak = 0;
    if ($concurrent) {
        $jobs = [];
        foreach ($renditions as $id) {
            $rate = $id === 'video' ? '18M' : '2M';
            $jobs[$id] = ['firstSequence' => 70000, 'expectedTicks' => 132608, 'arguments' => [
                '-re', '-f', 'lavfi', '-i', 'testsrc2=size='.$tracks[$id]['resolution'].':rate=25', '-t', '10.36',
                '-c:v', 'libx264', '-preset', 'ultrafast', '-profile:v', 'baseline', '-level', '4.0', '-b:v', $rate,
                '-minrate', $rate, '-maxrate', $rate, '-bufsize', $rate, '-x264-params', 'nal-hrd=cbr',
                '-g', '80', '-sc_threshold', '0', '-video_track_timescale', '12800',
            ]];
        }
        foreach (['zh' => 440, 'en' => 880] as $id => $frequency) {
            $jobs[$id] = ['firstSequence' => 70000, 'expectedTicks' => 497280, 'primingSamples' => 1024,
                'arguments' => ['-re', '-f', 'lavfi', '-i', "sine=frequency=$frequency:sample_rate=48000",
                    '-t', '10.36', '-c:a', 'aac', '-frag_duration', '3200000']];
        }
        $cancel = false;
        try {
            $peak = (new FragmentedMp4Encoder(12582912, 35))->runConcurrent($session, $jobs,
                static function () use (&$cancel) { return $cancel; },
                static function () use ($sink, $mode, &$cancel) {
                    request('blocked');
                    $sink->waitOne();
                    $cancel = $mode === 'pipe-cancel';
                });
        } catch (RuntimeException $error) {
            if (!$cancel || $error->getMessage() !== 'Encoding cancelled.') throw $error;
            return;
        }
        $exit = 0;
    } else {
        $exit = $directory();
        if ($exit === null) return;
    }
    try {
        $result = $session->finish($exit, true);
    } catch (UnexpectedValueException $error) {
        if (!in_array($argv[1] ?? '', ['receipt', 'descriptor'], true) || $error->getMessage() !== 'Object receipt mismatch.') throw $error;
        request('rejected');
        return;
    }
    $index = $result['index'];
    $video = (new PlaylistRenderer())->render($index, array_keys($tracks), static fn ($kind, $id) => "/$kind/$id?epoch=2");
    $usage = [];
    if ($dual && function_exists('getrusage') && in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true)) {
        foreach (['php' => 0, 'children' => 1] as $name => $who) {
            $stats = getrusage($who);
            if (!$stats) throw new RuntimeException('Missing process accounting.');
            $usage[$name] = [
                'cpuMs' => 1000 * ($stats['ru_utime.tv_sec'] + $stats['ru_stime.tv_sec'])
                    + ($stats['ru_utime.tv_usec'] + $stats['ru_stime.tv_usec']) / 1000,
                'maxRssBytes' => $stats['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024),
            ];
        }
    }
    request('release', compact('index', 'video', 'usage', 'peak') + ['phpPeakBytes' => memory_get_peak_usage(true), 'key' => base64_encode($key->bytes()), 'descriptorRef' => $result['descriptorRef'],
        'revision' => $result['descriptorRevision']]);
} finally {
    if (is_resource($encoder)) { proc_terminate($encoder); proc_close($encoder); }
    $session->abort();
}
