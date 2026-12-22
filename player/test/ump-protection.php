<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\{CompactMapping, KeyMaterial, MetaDescriptor, UnitContext, UnitProtector};

require __DIR__.'/../../vendor/autoload.php';

$key = new KeyMaterial(str_repeat("\x11", 32));
if (($argv[1] ?? '') === 'compact-vector') {
    $rows = [];
    foreach ([[null, 0, 9], [65536, 9, 32]] as [$sequence, $offset, $length]) {
        $rows[] = ['video', $sequence, 'v/video/0.m4s', $offset, $length, 41,
            base64_encode(str_repeat("\x22", 16)), base64_encode(str_repeat("\x33", 32))];
    }
    echo CompactMapping::encode('v', $rows, ['flag' => true]);
    exit;
}
if (($argv[1] ?? '') === 'custom') {
    echo (new MetaDescriptor())->seal('simulation', [], json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR), $key);
    exit;
}
if (($argv[1] ?? '') === 'capacity') {
    $rows = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    $descriptor = new MetaDescriptor();
    echo ($argv[2] ?? '') === 'compact' ? $descriptor->sealCompact('simulation', $rows, [], $key) : $descriptor->seal('simulation', $rows, [], $key);
    exit;
}
$context = new UnitContext('release-1', 'video', 'media', 65536, 'release-1/video/0.m4s', 1024, 32);
$clear = str_repeat('A', 32);
$protected = (new UnitProtector(true))->protect($clear, $context, $key, str_repeat("\x22", 16));
$meta = (new MetaDescriptor(true))->seal('release-1', ['tracks' => ['video']], ['title' => '中文', 'enabled' => true], $key, str_repeat("\x33", 12));
echo json_encode([
    'master' => base64_encode(str_repeat("\x11", 32)),
    'context' => $context,
    'clear' => base64_encode($clear),
    'ciphertext' => base64_encode($protected['ciphertext']),
    'nonce' => base64_encode($protected['nonce']),
    'tag' => base64_encode($protected['tag']),
    'meta' => base64_encode($meta),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
