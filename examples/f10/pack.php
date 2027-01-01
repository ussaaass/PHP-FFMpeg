<?php
declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\{PlaylistRenderer, SealedObjectSink, TranscodePlan, VodTranscoder};
use FFMpeg\Subtitle\SubtitleConverter;

require dirname(__DIR__, 2).'/vendor/autoload.php';
if (PHP_SAPI !== 'cli' || $argc !== 4) {
    throw new InvalidArgumentException('php pack.php input.mp4 authorized.json new-directory');
}
[, $input, $config, $out] = $argv;
$spec = json_decode(file_get_contents($config), true, 32, JSON_THROW_ON_ERROR);
$plan = TranscodePlan::create('sample')->source(realpath($input), $spec['videoStream'])
    ->frameRate($spec['fps'])->segmentDuration($spec['seconds'])->separate();
$ids = [];
foreach ($spec['variants'] as $variant) {
    $id = 'v'.count($ids);
    $plan->video($id, 'h264', $variant['height'], $variant['bitrate']);
    $ids[] = $id;
}
if (!$ids) throw new InvalidArgumentException('Video required');

// Trusted server-side selection. Never accept this list from the browser.
$audio = [];
foreach ($spec['authorizedAudio'] as $track) {
    $id = 'a'.count($audio);
    $lang = $track['language'];
    if (!preg_match('/^[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8})*$/D', $lang)
        || isset($audio[strtolower($lang)])) {
        throw new InvalidArgumentException('Expected one rendition per language');
    }
    $plan->audio($id, $track['stream'], $lang, $track['default'], $track['name'],
        channels: $track['channels'], copy: $track['copy'] ?? false);
    $ids[] = $id;
    $audio[strtolower($lang)] = ['id' => $id, 'lang' => $lang, 'name' => $track['name'], 'default' => $track['default']];
}
if (!$audio) throw new InvalidArgumentException('No authorized audio');
if (!mkdir($out, 0700)) throw new RuntimeException('Expected a fresh output directory');
function writeNew(string $path, $data): int {
    $file = fopen($path, 'xb');
    if (!$file) throw new RuntimeException('Cannot create output');
    $bytes = is_resource($data) ? stream_copy_to_stream($data, $file) : fwrite($file, $data);
    if (!fclose($file) || !$bytes || (is_string($data) && $bytes !== strlen($data))) {
        throw new RuntimeException('Incomplete output');
    }
    return $bytes;
}
$sink = new class($out) extends SealedObjectSink {
    public function __construct(private string $dir) { parent::__construct(64 * 1024 * 1024); }
    protected function submit(string $objectId, $stream): array {
        $file = $this->dir.'/'.hash('sha256', $objectId).'.mp4';
        $size = writeNew($file, $stream);
        return ['lengthBytes' => $size, 'sha256' => hash_file('sha256', $file)];
    }
    protected function discard(): void {} // Unpublished staging directory; discard on any CLI failure.
};
$result = (new VodTranscoder())->run($plan, $sink);
$renderer = new PlaylistRenderer();
$lists = $renderer->render($result['index'], $ids,
    fn($kind, $id) => $kind === 'object' ? hash('sha256', $id).'.mp4' : $id.'.m3u8');
$timing = $renderer->aacTiming($result['index'], $ids);
writeNew("$out/master.m3u8", $lists['master']);
foreach ($lists['media'] as $id => $text) writeNew("$out/$id.m3u8", $text);
$subtitles = [];
if (isset($spec['subtitle'])) {
    $s = $spec['subtitle'];
    $first = $timing['tracks'][0];
    $sub = (new SubtitleConverter())->convert(file_get_contents(dirname($config).'/'.$s['file']),
        'srt', 'captions', $s['language'], $s['label'], (int) round(1000 * $first['validSamples'] / $first['sampleRate']));
    $subtitles[] = $sub['track'];
    writeNew("$out/captions.vtt", $sub['webvtt']);
}
writeNew("$out/media.json", json_encode(['audio' => array_values($audio), 'timing' => $timing,
    'subtitles' => $subtitles], JSON_THROW_ON_ERROR));
$player = dirname(__DIR__, 2).'/player';
foreach (['index.html' => __DIR__.'/index.html', 'host.mjs' => __DIR__.'/host.mjs',
          'player.js' => $player.'/dist/index.js', 'hls.mjs' => $player.'/node_modules/hls.js/dist/hls.mjs'] as $name => $path) {
    writeNew("$out/$name", file_get_contents($path));
}
echo json_encode($result['receipts'], JSON_THROW_ON_ERROR), PHP_EOL;
