<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Encryption\CtrHmacV2;

// Standalone process only: observe the packager's filesystem calls without touching production code.
function fwrite($stream, string $bytes)
{
    if ($GLOBALS['fault'] === 'short' && stream_get_meta_data($stream)['uri'] === 'php://temp') {
        return \fwrite($stream, substr($bytes, 0, 16));
    }
    return \fwrite($stream, $bytes);
}

function rewind($stream): bool
{
    if ($GLOBALS['fault'] === 'rewind' && stream_get_meta_data($stream)['uri'] === 'php://temp') return false;
    return \rewind($stream);
}

function filesize(string $path)
{
    $size = \filesize($path);
    return $GLOBALS['fault'] === 'size' && basename($path) === 'stream.m4s' ? $size + 1 : $size;
}

function rename(string $from, string $to): bool
{
    if ($GLOBALS['fault'] === 'publish') return false;
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $GLOBALS['stageBytes'] += $file->getSize();
        if ($file->getFilename() === 'stream.m4s') {
            $GLOBALS['inodes'][$to . substr($file->getPathname(), strlen($from))] = $file->getInode();
        }
    }
    return \rename($from, $to);
}

function stream_copy_to_stream(...$args)
{
    throw new \RuntimeException('Unexpected package merge copy');
}

spl_autoload_register(static function (string $name): void {
    if (str_starts_with($name, 'FFMpeg\\')) {
        require dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', $name) . '.php';
    }
});

$root = sys_get_temp_dir() . '/v2-stage-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) throw new \RuntimeException('Cannot create test directory');
$target = $root . '/release';
$material = new KeyMaterial('42', 7, random_bytes(32));
$packager = new MediaPlaylistPackager();
$batch = [];
$stageBytes = 0;
$inodes = [];
try {
    foreach (['h264-360', 'h264-720', 'h264-1080', 'hevc-720', 'hevc-1080'] as $dir) {
        [$codec, $edge] = explode('-', $dir);
        $playlist = ($argv[1] ?? '') . '/' . $dir . '/index.m3u8';
        if (!is_file($playlist)) throw new \InvalidArgumentException('Expected a generated five-rendition media directory');
        $batch[] = ['playlist' => $playlist, 'videoCodec' => $codec, 'shortEdgePixels' => (int) $edge];
    }
    foreach (['short' => 'stage the complete', 'rewind' => 'stage the complete', 'size' => 'size does not match', 'publish' => 'publish'] as $fault => $expected) {
        try {
            $packager->packageSingleFile($batch[0]['playlist'], $target, 'release', 'h264', 360, $material);
            throw new \LogicException('Fault did not block publication');
        } catch (\RuntimeException $error) {
            if (!str_contains($error->getMessage(), $expected)) throw $error;
        }
        if (count(scandir($root)) !== 2) throw new \LogicException('Leaked partial package');
    }
    $fault = null;
    $result = $packager->packageSingleFileRenditions($batch, $target, 'release', $material);
    if (count($inodes) !== 5) throw new \LogicException('Expected five staged objects');
    foreach ($result['objects'] as $path) {
        if (fileinode($path) !== $inodes[$path]) throw new \LogicException('Published a different file');
    }
    echo json_encode(['stageBytes' => $stageBytes, 'objects' => count($inodes), 'mergeCopyBytes' => 0,
        'peakPhpBytes' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    rmdir($root);
}
