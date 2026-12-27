<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use FFMpeg\Format\Hls\Vod\VodTranscoder;

$results = (new VodTranscoder())->probeVideoToolboxDetails();
echo json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
exit(in_array(false, array_column($results, 'passed'), true) ? 1 : 0);
