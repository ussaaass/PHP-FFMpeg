<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\PlaylistRenderer;
use FFMpeg\Format\Hls\Vod\SealedObjectSink;
use FFMpeg\Format\Hls\Vod\TranscodePlan;
use FFMpeg\Format\Hls\Vod\VodTranscoder;

require __DIR__.'/../../vendor/autoload.php';

// The caller owns a fresh temporary directory containing the synthetic MP4.
foreach (['single', 'copy', 'mixed', 'audio', 'video'] as $name) {
    mkdir($name);
    $sink = new class(16777216) extends SealedObjectSink {
        protected function submit(string $objectId, $stream): array
        {
            $file = hash('sha256', $objectId).'.mp4';
            $length = file_put_contents($file, $stream);
            return ['lengthBytes' => $length, 'sha256' => hash_file('sha256', $file)];
        }

        protected function discard(): void {}
    };
    $plan = TranscodePlan::create('eos')->source(realpath('input.mp4'), $name === 'audio' ? null : 0)
        ->segmentDuration($name === 'video' ? 2.28 : 1.6);
    if ($name !== 'audio') {
        $plan->frameRate(25)->video('lo', 'h264', 180, 250000);
    }
    $plan->audio('en', 1, 'en', true, channels: 1, copy: $name === 'copy');
    if ($name === 'mixed') {
        $plan->audio('ja', 2, 'ja', sampleRate: 44100, channels: 1);
    }
    chdir($name);
    $index = (new VodTranscoder())->run($plan, $sink)['index'];
    $ids = array_keys($index->tracks());
    $renderer = new PlaylistRenderer();
    $lists = $renderer->render($index, $ids, static fn ($kind, $id) =>
        $kind === 'object' ? hash('sha256', $id).'.mp4' : $id.'.m3u8');
    foreach (['master' => $lists['master']] + $lists['media'] as $id => $list) {
        file_put_contents($id.'.m3u8', $list);
    }
    $tails = [];
    foreach ($index->tracks() as $id => $track) {
        $tails[$id] = end($track['segments'])['durationTicks'] / $track['timescale'];
    }
    file_put_contents('timing.json', json_encode([$renderer->aacTiming($index, $ids), $tails], JSON_THROW_ON_ERROR));
    chdir('..');
}
