<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\{ClosedUnit, DeliverySink, MediaIndex, PackagingSession, PlaylistRenderer, ReleasePlan, SealedObjectSink, VodPackager};

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\{KeyMaterial, UnitProtector};

require __DIR__.'/../../vendor/autoload.php';

$facts = json_decode(stream_get_contents(STDIN), true, 64, JSON_THROW_ON_ERROR);
$switching = ($argv[6] ?? '') === 'switching';
$version = $argv[7] ?? 'release';
$tracks = [];
foreach ($facts['tracks'] as $t) {
    $id = $t['trackId'];
    $tracks[$id] = ['codec' => $t['codec'], 'timescale' => $t['timescale'], 'bandwidth' => 2400000];
    if ($switching) $tracks[$id]['bandwidth'] = ['video' => 600000, 'high' => 1600000, 'hevc' => 1200000][$id] ?? 128000;
    $tracks[$id] += $t['kind'] === 'audio'
        ? ['channels' => 1, 'language' => $id, 'name' => strtoupper($id), 'default' => $id === 'zh']
        : ['resolution' => $id === 'video' ? '320x180' : '640x360'];
}
$sink = new class(16777216) extends SealedObjectSink {
    public array $objects = [];
    private bool $first = true;
    public function ready(string $objectId, int $length): bool
    {
        if (!$this->first) return true;
        $this->first = false;
        return false;
    }
    protected function submit(string $objectId, $stream): array
    {
        $bytes = $this->objects[$objectId] = stream_get_contents($stream);
        return ['sha256' => hash('sha256', $bytes), 'lengthBytes' => strlen($bytes)];
    }
    protected function discard(): void { $this->objects = []; }
};
if (($argv[3] ?? '') === 'stream') {
    $key = ($argv[4] ?? '') === 'lab' ? new KeyMaterial(random_bytes(32)) : null;
    $sink = new class implements DeliverySink {
        public array $objects = [];
        private array $receipts = [];
        private int $calls = 0;
        public function ready(string $objectId, int $length): bool { return ++$this->calls > 1; }
        public function begin(string $objectId): void { $this->objects[$objectId] = ''; }
        public function write(string $objectId, int $offset, string $bytes): void
        {
            if (strlen($this->objects[$objectId]) !== $offset || isset($this->receipts[$objectId])) {
                throw new LogicException('Invalid ordered delivery.');
            }
            $this->objects[$objectId] .= $bytes;
        }
        public function seal(string $objectId): void
        {
            $bytes = $this->objects[$objectId];
            $this->receipts[$objectId] = ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
        public function receipts(): array { return array_reverse($this->receipts, true); }
        public function abort(): void { $this->objects = $this->receipts = []; }
        public function assertStreaming(string $version): void
        {
            if ($this->receipts || strlen($this->objects[$version.'/video/0.m4s']) !== filesize('video.mp4') + filesize('video-0.m4s')) {
                throw new LogicException('Expected protected init and segment before seal.');
            }
        }
    };
}
$limit = ['grouped' => 2, 'bytes' => 512000][$argv[1]] ?? null;
$plan = new ReleasePlan($version, $tracks, $argv[1], (bool) $argv[2], $limit);
$packager = new VodPackager(nativeTiming: ($facts['nativeTiming'] ?? false));
$session = isset($key) ? $packager->openExperimentalProtected($plan, $sink, $key, ['title' => '中文'], (int) ($argv[5] ?? 1)) : $packager->openClear($plan, $sink);
if ($session->pushInit('video', new ClosedUnit('nonexistent', 1)) !== PackagingSession::WOULD_BLOCK) {
    throw new LogicException('Expected no consumption.');
}
$unit = static fn ($path) => new ClosedUnit($path, filesize($path));
foreach (array_keys($tracks) as $id) {
    $session->pushInit($id, $unit("$id.mp4"));
}
for ($i = 0; $i < max(array_map(static fn ($t) => count($t['segments']), $facts['tracks'])); ++$i) {
    foreach ($facts['tracks'] as $t) {
        $id = $t['trackId'];
        $s = $t['segments'][$i] ?? null;
        if ($s) $session->pushSegment($id, 65536 + $i, $unit("$id-$i.m4s"), $s['startTicks'], $s['packetTicks']);
        if (isset($key) && $i === 0 && $id === 'video' && $argv[1] === 'single' && $plan->joinInit()) {
            $sink->assertStreaming($version);
        }
    }
}
foreach ($facts['tracks'] as $t) {
    $session->finishTrack($t['trackId'], array_column($t['segments'], 'playlistTicks'), $t['durationTicks'],
        $t['primingSamples'] ?? 0, $t['kind'] === 'audio' ? 'decoded-control' : null);
}
$result = $session->finish(0, true);
$index = MediaIndex::fromJson($result['index']->toJson(), $version, isset($key) ? UnitProtector::PROFILE : 'clear');
if ($index->jsonSerialize() !== $result['index']->jsonSerialize()) throw new LogicException('Index round trip failed.');
foreach ($index->tracks() as $id => $track) {
    foreach (array_merge([$track['init']], $track['segments']) as $i => $range) {
        $path = $i ? $id.'-'.($i - 1).'.m4s' : "$id.mp4";
        $matches = substr($sink->objects[$range['objectId']], $range['offsetBytes'], $range['lengthBytes']) === file_get_contents($path);
        if ($matches === isset($key)) {
            throw new LogicException('Byte mismatch.');
        }
    }
}
$renderer = new PlaylistRenderer();
$resolve = static fn ($kind, $id) => "/$kind/$id?epoch=2";
$all = $renderer->render($index, ['video', 'high', 'hevc', 'zh', 'en'], $resolve);
$audio = $renderer->render($index, [$switching ? 'zh' : 'control'], $resolve);
if ($switching) {
    $selection = ['video', 'high', 'zh', 'en'];
    $timing = $renderer->aacTiming($index, $selection);
    $video = $renderer->render($index, $selection, $resolve);
    $hevc = $renderer->render($index, ['hevc', 'zh', 'en'], $resolve);
    if (!isset($key)) {
        echo json_encode(['objects' => array_map('base64_encode', $sink->objects)] + compact('index', 'video', 'hevc', 'timing'), JSON_THROW_ON_ERROR);
        exit;
    }
}
if (isset($key)) {
    if ($index->jsonSerialize()['profile'] !== UnitProtector::PROFILE) throw new LogicException('Wrong profile');
    $objects = $sink->objects;
    $meta = $objects[$result['descriptorRef']];
    unset($objects[$result['descriptorRef']]);
    if (!$switching) $video = $renderer->render($index, [($argv[6] ?? '') === 'high' ? 'high' : 'video', 'zh', 'en'], $resolve);
    echo json_encode(['objects' => array_map('base64_encode', $objects), 'meta' => base64_encode($meta),
        'key' => base64_encode($key->bytes())] + compact('index', 'video', 'audio') + ($switching ? compact('hevc', 'timing') : []), JSON_THROW_ON_ERROR);
    exit;
}
echo json_encode(compact('index', 'all', 'audio'), JSON_THROW_ON_ERROR);
