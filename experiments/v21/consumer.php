<?php

declare(strict_types=1);

use FFMpeg\FFMpeg;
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
echo json_encode([hash('sha256', serialize($surface)), $video->getFormat()->get('duration'), hash_file('sha256', 'source.mkv')], JSON_THROW_ON_ERROR);
