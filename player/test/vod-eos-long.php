<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\PlaylistRenderer;
use FFMpeg\Format\Hls\Vod\SealedObjectSink;
use FFMpeg\Format\Hls\Vod\TranscodePlan;
use FFMpeg\Format\Hls\Vod\VodTranscoder;

require __DIR__.'/../../vendor/autoload.php';

$sink = new class(16777216) extends SealedObjectSink {
    protected function submit(string $objectId, $stream): array
    {
        $file = hash('sha256', $objectId).'.mp4';
        $length = file_put_contents($file, $stream);
        return ['lengthBytes' => $length, 'sha256' => hash_file('sha256', $file)];
    }

    protected function discard(): void {}
};
$rate = (int) $argv[1];
$plan = TranscodePlan::create('long')->source(realpath('input.mp4'), null)
    ->segmentDuration((float) $argv[2])
    ->audio('en', 0, 'en', true, sampleRate: $rate, channels: 1);
$index = (new VodTranscoder())->run($plan, $sink)['index'];
$renderer = new PlaylistRenderer();
$lists = $renderer->render($index, ['en'], static fn ($kind, $id) =>
    $kind === 'object' ? hash('sha256', $id).'.mp4' : $id.'.m3u8');
file_put_contents('index.json', $index->toJson());
file_put_contents('master.m3u8', $lists['master']);
file_put_contents('en.m3u8', $lists['media']['en']);
file_put_contents('timing.json', json_encode($renderer->aacTiming($index, ['en']), JSON_THROW_ON_ERROR));
