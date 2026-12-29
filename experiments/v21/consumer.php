<?php

declare(strict_types=1);

use FFMpeg\FFMpeg;
use FFMpeg\Format\Hls\Vod\{MediaIndex, PlaylistRenderer, SealedObjectSink, TranscodePlan, VodTranscoder};
use FFMpeg\Media\{Audio, Video, AbstractStreamableMedia};
use FFMpeg\Waveform\PeakOptions;

require getcwd().'/vendor/autoload.php';
$upgrade = $argv[1] === 'upgrade';
function check(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Consumer contract mismatch.');
    }
}

$surface = [];
foreach ([Audio::class, Video::class, AbstractStreamableMedia::class] as $class) {
    foreach (['inspectMetadata', 'sanitizeMetadata', 'waveformPeaks'] as $method) {
        check(method_exists($class, $method) === ($upgrade && ($method !== 'waveformPeaks' || $class !== AbstractStreamableMedia::class)));
    }
    foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (!in_array($method->name, ['inspectMetadata', 'sanitizeMetadata', 'waveformPeaks'], true)) {
            $surface[$class][$method->name] = [(string) $method->getReturnType(), array_map('strval', $method->getParameters())];
        }
    }
}
$driver = FFMpeg::create();
$video = $driver->open('source.mkv');
check($video instanceof Video && count($video->getStreams()) === 3);
if ($upgrade) {
    check($video->inspectMetadata()->jsonSerialize()['status'] === 'planned');
    check($video->sanitizeMetadata('clean.mkv')->verified());
    $options = PeakOptions::frames(2048, streamIndex: 1);
    $windows = $video->waveformPeaks($options)->collect()['windows'];
    check($windows == $driver->open('clean.mkv')->waveformPeaks($options)->collect()['windows']);
    $last = end($windows);
    check($last->frameCount() > 0 && $last->frameCount() < 2048 && count($last->max()) === 2);
    fprintf(STDERR, "%d windows, tail %d\n", count($windows), $last->frameCount());
}

// Preserve the stable release's exact bytes across both Composer transitions.
if ($argv[1] === 'install') {
    mkdir('objects', 0700);
    $sink = new class(16777216) extends SealedObjectSink {
        protected function submit(string $objectId, $stream): array
        {
            $file = 'objects/'.hash('sha256', $objectId);
            $length = file_put_contents($file, $stream);
            return ['lengthBytes' => $length, 'sha256' => hash_file('sha256', $file)];
        }

        protected function discard(): void {}
    };
    $plan = TranscodePlan::create('legacy')->source(realpath('base.mp4'), 0)
        ->frameRate(25)->segmentDuration(3.2)->video('main', 'h264', 96, 300000)
        ->audio('en', 1, 'en', true)->groupBySegments(10)->joinInit();
    $pack = (new VodTranscoder())->run($plan, $sink);
    file_put_contents('index.json', $pack['index']->toJson());
    file_put_contents('receipts.json', json_encode($pack['receipts'], JSON_THROW_ON_ERROR));
}
$receipts = json_decode(file_get_contents('receipts.json'), true, 512, JSON_THROW_ON_ERROR);
check(count($receipts) === 2);
foreach ($receipts as $id => $receipt) {
    $file = 'objects/'.hash('sha256', $id);
    check(filesize($file) === $receipt['lengthBytes'] && hash_file('sha256', $file) === $receipt['sha256']);
}
$index = MediaIndex::fromJson(file_get_contents('index.json'), 'legacy', 'clear');
$lists = (new PlaylistRenderer())->render($index, ['main', 'en'], static fn ($kind, $id) => '/'.$kind.'/'.$id);
check(substr_count(json_encode($lists, JSON_THROW_ON_ERROR), '#EXT-X-ENDLIST') === 2);
echo json_encode([hash('sha256', serialize($surface)), $video->getFormat()->get('duration'),
    hash_file('sha256', 'source.mkv'), hash('sha256', serialize($lists))], JSON_THROW_ON_ERROR);
