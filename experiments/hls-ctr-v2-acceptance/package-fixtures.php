<?php

declare(strict_types=1);

/**
 * Package a 5-rendition mixed-codec V2 release (H.264 360/720/1080 + HEVC hvc1 720/1080)
 * from the output of `generate-500ms-media.sh` (C9, C17, C19).
 *
 * Derives RESOLUTION, CODECS (including exact avc1 profile/level and audio presence),
 * BANDWIDTH, AVERAGE-BANDWIDTH, and `#EXT-X-INDEPENDENT-SEGMENTS` directly from the
 * actual source `init.mp4`, fragment reports, and published byte ranges — never from
 * hardcoded constants.
 *
 * Usage:
 *   php package-fixtures.php <source-media-dir> <output-dir> [layout=single|multi]
 *   V2_LARGE=1 php package-fixtures.php <source-media-dir> <output-dir> large-cut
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

if (!in_array($layout, ['single', 'multi'], true) && !($layout === 'large-cut' && getenv('V2_LARGE') === '1')) {
    throw new InvalidArgumentException("Unsupported layout '{$layout}'; expected 'single' or 'multi'.");
}
if (file_exists($output)) {
    throw new RuntimeException("Refusing to overwrite existing fixture output directory: {$output}");
}

function fixtureU32(string $s, int $off): int
{
    $v = unpack('Nval', substr($s, $off, 4));
    if ($v === false) {
        throw new RuntimeException('Truncated uint32 in init.');
    }
    return (int) $v['val'];
}

/** @return array<int,array{type:string,payload:int,end:int}> */
function fixtureParseBoxes(string $s, int $start, int $end): array
{
    $out = [];
    $off = $start;
    while ($off < $end) {
        if ($off + 8 > $end) {
            throw new RuntimeException('Truncated box header in init.');
        }
        $size = fixtureU32($s, $off);
        $type = substr($s, $off + 4, 4);
        $hdr = 8;
        if ($size === 0) {
            $size = $end - $off;
        }
        if ($size < $hdr || $off + $size > $end) {
            throw new RuntimeException("Invalid box {$type} in init.");
        }
        $out[] = ['type' => $type, 'payload' => $off + $hdr, 'end' => $off + $size];
        $off += $size;
    }
    return $out;
}

/**
 * Format an ISO/IEC 14496-15 / RFC 6381 HEVC codec string from an `hvcC` box payload (C20).
 * Encodes all six general_constraint_indicator_flags bytes in order, omitting only trailing zero bytes.
 */
function formatHevcCodecString(string $hvcCPayload): string
{
    if (strlen($hvcCPayload) < 13) {
        throw new RuntimeException('Truncated hvcC payload in init.');
    }
    $generalByte = ord($hvcCPayload[1]);
    $space = ($generalByte >> 6) & 0x03;
    $tier = ($generalByte >> 5) & 0x01;
    $profileIdc = $generalByte & 0x1f;
    $spaceChar = ['', 'A', 'B', 'C'][$space];
    $tierChar = $tier ? 'H' : 'L';
    $compatRaw = fixtureU32($hvcCPayload, 2);
    $compatRev = 0;
    for ($bit = 0; $bit < 32; ++$bit) {
        $compatRev = ($compatRev << 1) | (($compatRaw >> $bit) & 1);
    }
    $levelIdc = ord($hvcCPayload[12]);

    $constraintBytes = [];
    for ($i = 0; $i < 6; ++$i) {
        $constraintBytes[] = ord($hvcCPayload[6 + $i]);
    }
    $lastNonZero = -1;
    for ($i = 5; $i >= 0; --$i) {
        if ($constraintBytes[$i] !== 0) {
            $lastNonZero = $i;
            break;
        }
    }
    $constraintSuffix = '';
    for ($i = 0; $i <= $lastNonZero; ++$i) {
        $constraintSuffix .= sprintf('.%X', $constraintBytes[$i]);
    }

    return sprintf('hvc1.%s%d.%X.%s%d%s', $spaceChar, $profileIdc, $compatRev, $tierChar, $levelIdc, $constraintSuffix);
}

/**
 * Derive exact resolution, video/audio RFC-6381 CODECS string, and audio presence
 * from an actual `init.mp4` using ffprobe + exact avcC/hvcC byte inspection (C19, C20).
 *
 * @return array{width:int,height:int,codecs:string,hasAudio:bool}
 */
function inspectInitMetadata(string $initPath, string $videoCodec): array
{
    $cmd = sprintf('ffprobe -v error -print_format json -show_streams %s', escapeshellarg($initPath));
    $json = shell_exec($cmd);
    if (!is_string($json) || $json === '') {
        throw new RuntimeException("ffprobe failed on {$initPath}");
    }
    $probe = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $video = null;
    $hasAudio = false;
    foreach ($probe['streams'] ?? [] as $stream) {
        if (($stream['codec_type'] ?? '') === 'video' && $video === null) {
            $video = $stream;
        } elseif (($stream['codec_type'] ?? '') === 'audio') {
            $hasAudio = true;
        }
    }
    if ($video === null) {
        throw new RuntimeException("No video stream found in {$initPath}");
    }
    $width = (int) ($video['width'] ?? 0);
    $height = (int) ($video['height'] ?? 0);
    if ($width <= 0 || $height <= 0) {
        throw new RuntimeException("Invalid video dimensions in {$initPath}");
    }

    $initBytes = file_get_contents($initPath);
    if ($initBytes === false) {
        throw new RuntimeException("Unable to read {$initPath}");
    }
    $videoCodecStr = null;
    $top = fixtureParseBoxes($initBytes, 0, strlen($initBytes));
    foreach ($top as $b) {
        if ($b['type'] !== 'moov') {
            continue;
        }
        foreach (fixtureParseBoxes($initBytes, $b['payload'], $b['end']) as $tc) {
            if ($tc['type'] !== 'trak') {
                continue;
            }
            $tChildren = fixtureParseBoxes($initBytes, $tc['payload'], $tc['end']);
            $mdia = null;
            foreach ($tChildren as $c) {
                if ($c['type'] === 'mdia') {
                    $mdia = $c;
                    break;
                }
            }
            if ($mdia === null) {
                continue;
            }
            $mChildren = fixtureParseBoxes($initBytes, $mdia['payload'], $mdia['end']);
            $handler = '';
            $minf = null;
            foreach ($mChildren as $c) {
                if ($c['type'] === 'hdlr') {
                    $handler = substr($initBytes, $c['payload'] + 8, 4);
                } elseif ($c['type'] === 'minf') {
                    $minf = $c;
                }
            }
            if ($handler !== 'vide' || $minf === null) {
                continue;
            }
            $stbl = null;
            foreach (fixtureParseBoxes($initBytes, $minf['payload'], $minf['end']) as $c) {
                if ($c['type'] === 'stbl') {
                    $stbl = $c;
                    break;
                }
            }
            if ($stbl === null) {
                continue;
            }
            foreach (fixtureParseBoxes($initBytes, $stbl['payload'], $stbl['end']) as $c) {
                if ($c['type'] !== 'stsd') {
                    continue;
                }
                $entries = fixtureParseBoxes($initBytes, $c['payload'] + 8, $c['end']);
                if ($entries === []) {
                    continue;
                }
                $entry = $entries[0];
                foreach (fixtureParseBoxes($initBytes, $entry['payload'] + 78, $entry['end']) as $cfg) {
                    if ($videoCodec === 'h264' && $cfg['type'] === 'avcC') {
                        $p = substr($initBytes, $cfg['payload'], 4);
                        $videoCodecStr = sprintf('avc1.%02x%02x%02x', ord($p[1]), ord($p[2]), ord($p[3]));
                    } elseif ($videoCodec === 'hevc' && $cfg['type'] === 'hvcC') {
                        $videoCodecStr = formatHevcCodecString(substr($initBytes, $cfg['payload'], 13));
                    }
                }
            }
        }
    }
    if ($videoCodecStr === null) {
        throw new RuntimeException("Unable to derive RFC-6381 codec string from {$initPath}");
    }

    $codecs = $hasAudio ? ($videoCodecStr . ',mp4a.40.2') : $videoCodecStr;
    return ['width' => $width, 'height' => $height, 'codecs' => $codecs, 'hasAudio' => $hasAudio];
}

/**
 * Compute RFC 8216 §4.1 peak and average bandwidth (bits/sec) from the published playlist
 * byte ranges or object file sizes (C19, C21).
 *
 * Peak bandwidth evaluates contiguous segment windows whose duration lies in
 * [0.5 * targetDuration, 1.5 * targetDuration]. When no window qualifies (e.g. a
 * short-only playlist whose total duration is < 0.5 * targetDuration), peak falls
 * back to average bandwidth.
 *
 * @return array{bandwidth:int,averageBandwidth:int}
 */
function computePublishedBitrate(string $playlistPath, string $outputReal, string $layout): array
{
    $lines = file($playlistPath, FILE_IGNORE_NEW_LINES) ?: [];
    $targetDuration = null;
    $segments = [];
    $totalBytes = 0;
    $totalSec = 0.0;
    $maxSegDur = 0.0;
    $pendingDur = null;
    $pendingBytes = null;

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (preg_match('/^#EXT-X-TARGETDURATION:(\d+)$/', $trimmed, $m)) {
            $targetDuration = (int) $m[1];
        } elseif (preg_match('/^#EXTINF:([0-9.]+),/', $trimmed, $m)) {
            $pendingDur = (float) $m[1];
        } elseif (preg_match('/^#EXT-X-BYTERANGE:(\d+)@(\d+)$/', $trimmed, $m)) {
            $pendingBytes = (int) $m[1];
        } elseif ($trimmed !== '' && $trimmed[0] !== '#') {
            $segBytes = $pendingBytes;
            if ($segBytes === null && $layout === 'multi') {
                $objPath = $outputReal . '/' . ltrim($trimmed, '/');
                $segBytes = is_file($objPath) ? (int) filesize($objPath) : 0;
            }
            if ($pendingDur !== null && $pendingDur > 0 && $segBytes !== null && $segBytes > 0) {
                $segments[] = ['duration' => $pendingDur, 'bytes' => $segBytes];
                $totalBytes += $segBytes;
                $totalSec += $pendingDur;
                if ($pendingDur > $maxSegDur) {
                    $maxSegDur = $pendingDur;
                }
            }
            $pendingDur = null;
            $pendingBytes = null;
        }
    }

    $avgBps = $totalSec > 0 ? ($totalBytes * 8.0) / $totalSec : 0.0;
    $resolvedTarget = $targetDuration !== null && $targetDuration > 0
        ? (float) $targetDuration
        : ($maxSegDur > 0 ? ceil($maxSegDur) : 0.0);
    $minWin = 0.5 * $resolvedTarget;
    $maxWin = 1.5 * $resolvedTarget;
    $peakBps = 0.0;
    $foundWindow = false;
    $count = count($segments);

    if ($resolvedTarget > 0) {
        for ($i = 0; $i < $count; ++$i) {
            $winDur = 0.0;
            $winBytes = 0;
            for ($j = $i; $j < $count; ++$j) {
                $winDur += $segments[$j]['duration'];
                $winBytes += $segments[$j]['bytes'];
                if ($winDur > $maxWin + 1e-9) {
                    break;
                }
                if ($winDur >= $minWin - 1e-9) {
                    $bps = ($winBytes * 8.0) / $winDur;
                    if ($bps > $peakBps) {
                        $peakBps = $bps;
                    }
                    $foundWindow = true;
                }
            }
        }
    }

    if (!$foundWindow) {
        $peakBps = $avgBps;
    }

    return [
        'bandwidth' => max(1, (int) ceil($peakBps)),
        'averageBandwidth' => max(1, (int) ceil($avgBps)),
    ];
}

$assetId = '42';
$keyId = 7;
$versionId = 'release-1';
$key = hex2bin('00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff');
$keyMaterial = new KeyMaterial($assetId, $keyId, $key);

if ($layout === 'large-cut') {
    // Repeat the generated playlist only. The browser exposes the final pass with its original DTS.
    $dir = $source . '/h264-1080';
    $text = file_get_contents($dir . '/index.m3u8');
    if (!$text || !preg_match('/\A(.+?)(#EXTINF:.+)#EXT-X-ENDLIST\s*\z/s', $text, $parts)) {
        throw new InvalidArgumentException('Expected a generated AVC 1080p VOD playlist');
    }
    preg_match_all('/^seg-\d+\.m4s$/m', $parts[2], $names);
    $segments = $names[0];
    if (!$segments || count($segments) !== substr_count($parts[2], '#EXTINF:')) {
        throw new InvalidArgumentException('Expected generated segment filenames');
    }
    $bytes = array_sum(array_map(static fn ($name) => filesize($dir . '/' . $name), $segments));
    $loops = 2 + intdiv(4 * 1024 ** 3, max(1, $bytes));
    if (!$bytes || $loops * count($segments) > 65535) throw new InvalidArgumentException('Unsupported fixture size');
    $temp = sys_get_temp_dir() . '/v2-loop-' . bin2hex(random_bytes(8));
    if (!mkdir($temp, 0700)) throw new RuntimeException('Unable to create temporary source');
    try {
        foreach (array_merge(['init.mp4'], $segments) as $name) {
            if (!copy($dir . '/' . $name, $temp . '/' . $name)) throw new RuntimeException('Fixture copy failed');
        }
        $loop = $parts[1] . str_repeat($parts[2], $loops) . "#EXT-X-ENDLIST\n";
        if (file_put_contents($temp . '/loop.m3u8', $loop) !== strlen($loop)) throw new RuntimeException('Playlist write failed');
        $result = (new MediaPlaylistPackager())->packageSingleFile($temp . '/loop.m3u8', $output, $versionId, 'h264', 1080, $keyMaterial);
        echo json_encode(['object' => $result['objects'][0], 'bytes' => filesize($result['objects'][0]), 'loops' => $loops], JSON_THROW_ON_ERROR), PHP_EOL;
    } finally {
        foreach (glob($temp . '/*') as $path) unlink($path);
        rmdir($temp);
    }
    return;
}

$specs = [
    ['videoCodec' => 'h264', 'shortEdgePixels' => 360],
    ['videoCodec' => 'h264', 'shortEdgePixels' => 720],
    ['videoCodec' => 'h264', 'shortEdgePixels' => 1080],
    ['videoCodec' => 'hevc', 'shortEdgePixels' => 720],
    ['videoCodec' => 'hevc', 'shortEdgePixels' => 1080],
];

$allIndependent = true;
$renditions = [];
$initMeta = [];
foreach ($specs as $spec) {
    $dir = sprintf('%s/%s-%d', rtrim($source, '/'), $spec['videoCodec'], $spec['shortEdgePixels']);
    $initMeta[$spec['videoCodec']][$spec['shortEdgePixels']] = inspectInitMetadata($dir . '/init.mp4', $spec['videoCodec']);
    $reportPath = $dir . '/fragment-report.json';
    if (is_file($reportPath)) {
        $rep = json_decode(file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
        foreach ($rep as $segInfo) {
            if (($segInfo['startsWithKeyframe'] ?? false) !== true) {
                $allIndependent = false;
            }
        }
    } else {
        $allIndependent = false;
    }
    $renditions[] = [
        'playlist' => $dir . '/index.m3u8',
        'videoCodec' => $spec['videoCodec'],
        'shortEdgePixels' => $spec['shortEdgePixels'],
    ];
}

$packager = new MediaPlaylistPackager();
$result = $layout === 'single'
    ? $packager->packageSingleFileRenditions($renditions, $output, $versionId, $keyMaterial)
    : $packager->packageRenditions($renditions, $output, $versionId, $keyMaterial);

$masterLines = ['#EXTM3U', '#EXT-X-VERSION:7'];
if ($allIndependent) {
    $masterLines[] = '#EXT-X-INDEPENDENT-SEGMENTS';
}
$manifestVariants = [];
$outputReal = realpath($output);

foreach ($specs as $spec) {
    $codec = $spec['videoCodec'];
    $edge = $spec['shortEdgePixels'];
    $meta = $initMeta[$codec][$edge];
    $playlistPath = $result['playlists'][$codec][$edge];
    $bitrate = computePublishedBitrate($playlistPath, $outputReal, $layout);
    $relPlaylist = str_replace(DIRECTORY_SEPARATOR, '/', substr($playlistPath, strlen($outputReal) + 1));

    $masterLines[] = sprintf(
        '#EXT-X-STREAM-INF:BANDWIDTH=%d,AVERAGE-BANDWIDTH=%d,RESOLUTION=%dx%d,CODECS="%s"',
        $bitrate['bandwidth'],
        $bitrate['averageBandwidth'],
        $meta['width'],
        $meta['height'],
        $meta['codecs']
    );
    $masterLines[] = $relPlaylist;
    $manifestVariants[] = [
        'videoCodec' => $codec,
        'shortEdgePixels' => $edge,
        'width' => $meta['width'],
        'height' => $meta['height'],
        'hasAudio' => $meta['hasAudio'],
        'bandwidth' => $bitrate['bandwidth'],
        'averageBandwidth' => $bitrate['averageBandwidth'],
        'playlist' => $relPlaylist,
        'codecs' => $meta['codecs'],
    ];
}

file_put_contents($outputReal . '/master.m3u8', implode("\n", $masterLines) . "\n");
file_put_contents($outputReal . '/manifest.json', json_encode([
    'layout' => $layout,
    'assetId' => $assetId,
    'keyId' => $keyId,
    'versionId' => $versionId,
    'allIndependentSegments' => $allIndependent,
    'masterPlaylist' => 'master.m3u8',
    'objectCount' => count($result['objects']),
    'variants' => $manifestVariants,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

fwrite(STDOUT, json_encode([
    'layout' => $layout,
    'groups' => count($result['playlists']),
    'variants' => count($manifestVariants),
    'objects' => count($result['objects']),
    'allIndependent' => $allIndependent,
    'master' => $outputReal . '/master.m3u8',
], JSON_THROW_ON_ERROR) . PHP_EOL);
