<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\{MediaIndex, PlaylistRenderer};

require __DIR__.'/../../vendor/autoload.php';

$index = MediaIndex::fromJson(stream_get_contents(STDIN), 'release', 'clear');
$renderer = new PlaylistRenderer();
$resolve = static fn ($kind, $id) => "/$kind/$id?epoch=3";
$sets = [];
foreach (['all' => ['video', 'high', 'hevc', 'zh', 'en'], 'audio' => ['control']] as $name => $selection) {
    $sets[$name]['master'] = $renderer->renderMaster($index, $selection, $resolve);
    foreach ($selection as $id) {
        $sets[$name]['media'][$id] = $renderer->renderMedia($index, $selection, $id, $resolve);
    }
}
echo json_encode($sets, JSON_THROW_ON_ERROR);
