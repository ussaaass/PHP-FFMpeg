<?php

declare(strict_types=1);

/**
 * Package a 5-rendition mixed-codec V2 release (H.264 360/720/1080 + HEVC hvc1 720/1080)
 * from the output of `generate-500ms-media.sh` (C9, C17).
 *
 * Uses one asset (`42`), one key (`7`), and one release (`release-1`) across all
 * 5 renditions and emits a mixed `master.m3u8` + `manifest.json` directly from
 * the packager's returned playlist map (never hardcoding legacy flat paths).
 *
 * Usage:
 *   php package-fixtures.php <source-media-dir> <output-dir> [layout=single|multi]
 */

$autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'FFMpeg\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $file = dirname(__DIR__, 2) . '/src/FFMpeg/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
}

use FFMpeg\Format\Hls\Encryption\CtrHmacV2\KeyMaterial;
use FFMpeg\Format\Hls\Encryption\CtrHmacV2\MediaPlaylistPackager;

$source = $argv[1] ?? dirname(__DIR__) . '/hls-ctr-progressive-demo/output';
$output = $argv[2] ?? __DIR__ . '/output';
$layout = $argv[3] ?? 'single';

if (!in_array($layout, ['single', 'multi'], true)) {
    throw new InvalidArgumentException("Unsupported layout '{$layout}'; expected 'single' or 'multi'.");
}
if (file_exists($output)) {
    throw new RuntimeException("Refusing to overwrite existing fixture output directory: {$output}");
}

$assetId = '42';
$keyId = 7;
$versionId = 'release-1';
$key = hex2bin('00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff');
$keyMaterial = new KeyMaterial($assetId, $keyId, $key);

$specs = [
    ['videoCodec' => 'h264', 'shortEdgePixels' => 360, 'width' => 640, 'height' => 360, 'bandwidth' => 700000, 'avgBandwidth' => 500000, 'codecs' => 'avc1.64001e,mp4a.40.2'],
    ['videoCodec' => 'h264', 'shortEdgePixels' => 720, 'width' => 1280, 'height' => 720, 'bandwidth' => 2200000, 'avgBandwidth' => 1500000, 'codecs' => 'avc1.64001f,mp4a.40.2'],
    ['videoCodec' => 'h264', 'shortEdgePixels' => 1080, 'width' => 1920, 'height' => 1080, 'bandwidth' => 5500000, 'avgBandwidth' => 4000000, 'codecs' => 'avc1.640028,mp4a.40.2'],
    ['videoCodec' => 'hevc', 'shortEdgePixels' => 720, 'width' => 1280, 'height' => 720, 'bandwidth' => 1500000, 'avgBandwidth' => 1000000, 'codecs' => 'hvc1.1.6.L93.B0,mp4a.40.2'],
    ['videoCodec' => 'hevc', 'shortEdgePixels' => 1080, 'width' => 1920, 'height' => 1080, 'bandwidth' => 3500000, 'avgBandwidth' => 2500000, 'codecs' => 'hvc1.1.6.L120.B0,mp4a.40.2'],
];

$renditions = array_map(static function (array $spec) use ($source): array {
    return [
        'playlist' => sprintf('%s/%s-%d/index.m3u8', rtrim($source, '/'), $spec['videoCodec'], $spec['shortEdgePixels']),
        'videoCodec' => $spec['videoCodec'],
        'shortEdgePixels' => $spec['shortEdgePixels'],
    ];
}, $specs);

$packager = new MediaPlaylistPackager();
$result = $layout === 'single'
    ? $packager->packageSingleFileRenditions($renditions, $output, $versionId, $keyMaterial)
    : $packager->packageRenditions($renditions, $output, $versionId, $keyMaterial);

$masterLines = ['#EXTM3U', '#EXT-X-VERSION:7', '#EXT-X-INDEPENDENT-SEGMENTS'];
$manifestVariants = [];
$outputReal = realpath($output);

foreach ($specs as $spec) {
    $playlistPath = $result['playlists'][$spec['videoCodec']][$spec['shortEdgePixels']];
    $relPlaylist = str_replace(DIRECTORY_SEPARATOR, '/', substr($playlistPath, strlen($outputReal) + 1));
    $masterLines[] = sprintf(
        '#EXT-X-STREAM-INF:BANDWIDTH=%d,AVERAGE-BANDWIDTH=%d,RESOLUTION=%dx%d,CODECS="%s"',
        $spec['bandwidth'],
        $spec['avgBandwidth'],
        $spec['width'],
        $spec['height'],
        $spec['codecs']
    );
    $masterLines[] = $relPlaylist;
    $manifestVariants[] = [
        'videoCodec' => $spec['videoCodec'],
        'shortEdgePixels' => $spec['shortEdgePixels'],
        'playlist' => $relPlaylist,
        'codecs' => $spec['codecs'],
    ];
}

file_put_contents($outputReal . '/master.m3u8', implode("\n", $masterLines) . "\n");
file_put_contents($outputReal . '/manifest.json', json_encode([
    'layout' => $layout,
    'assetId' => $assetId,
    'keyId' => $keyId,
    'versionId' => $versionId,
    'masterPlaylist' => 'master.m3u8',
    'objectCount' => count($result['objects']),
    'variants' => $manifestVariants,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

fwrite(STDOUT, json_encode([
    'layout' => $layout,
    'groups' => count($result['playlists']),
    'variants' => count($manifestVariants),
    'objects' => count($result['objects']),
    'master' => $outputReal . '/master.m3u8',
], JSON_THROW_ON_ERROR) . PHP_EOL);
