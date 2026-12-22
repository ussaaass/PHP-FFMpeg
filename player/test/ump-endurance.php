<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\KeyMaterial;
use FFMpeg\Format\Hls\Vod\{ClosedUnit, PlaylistRenderer, ReleasePlan, SealedObjectSink, VodPackager};

require __DIR__.'/../../vendor/autoload.php';

// Only the two generated, continuous FFmpeg tracks in this private fixture directory.
$tracks = [
    'video' => ['codec' => 'avc1.42c01e', 'timescale' => 12800, 'resolution' => '320x180', 'bandwidth' => 100000],
    'zh' => ['codec' => 'mp4a.40.2', 'timescale' => 48000, 'channels' => 1, 'language' => 'zh',
        'name' => 'ZH', 'default' => true, 'bandwidth' => 128000],
];
$sink = new class(16777216) extends SealedObjectSink {
    protected function submit(string $objectId, $stream): array
    {
        $file = str_replace('/', '-', $objectId);
        $length = file_put_contents($file, $stream);
        if (!$length) throw new RuntimeException('Failed to save fixture.');
        return ['lengthBytes' => $length, 'sha256' => hash_file('sha256', $file)];
    }
    protected function discard(): void {} // The Node harness removes the entire private directory.
};
$key = new KeyMaterial(random_bytes(32));
$plan = new ReleasePlan('endurance', $tracks, 'grouped', true, 100);
$session = (new VodPackager())->openExperimentalProtected($plan, $sink, $key, [], 2);
$unit = static fn ($path) => new ClosedUnit($path, filesize($path));
foreach ($tracks as $id => $spec) {
    $playlist = file_get_contents("$id.m3u8");
    if (!str_contains($playlist, '#EXT-X-ENDLIST')) throw new RuntimeException('Incomplete fixture.');
    preg_match_all('/^#EXTINF:([\d.]+),/m', $playlist, $matches);
    $ticks = array_map(static fn ($value) => (int) round((float) $value * $spec['timescale']), $matches[1]);
    $session->pushInit($id, $unit("$id.mp4"));
    $start = 0;
    foreach ($ticks as $i => $duration) {
        // FFmpeg's last EXTINF excludes padding; the SDK probes complete AAC packets.
        $span = $id === 'zh' ? intdiv($duration + 1023, 1024) * 1024 : $duration;
        $session->pushSegment($id, 65536 + $i, $unit("$id-$i.m4s"), $start, $span);
        $start += $span;
    }
    $valid = intdiv((int) $argv[1] * $spec['timescale'], 100);
    $session->finishTrack($id, $ticks, $valid, $id === 'zh' ? (int) $argv[2] : 0, $id === 'zh' ? 'decoded-control' : null);
}
$result = $session->finish(0, true);
$index = $result['index'];
$video = (new PlaylistRenderer())->render($index, array_keys($tracks), static fn ($kind, $id) => "/$kind/$id?epoch=2");
echo json_encode(compact('index', 'video') + ['key' => base64_encode($key->bytes()),
    'meta' => base64_encode(file_get_contents(str_replace('/', '-', $result['descriptorRef']))),
    'phpPeak' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR);
