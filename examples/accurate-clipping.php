<?php

declare(strict_types=1);

use FFMpeg\Clipping\{AccurateClipper, ClipException, Interval};
use FFMpeg\FFMpeg;

require dirname(__DIR__).'/vendor/autoload.php';

// Run with the synthetic media directory and a new output directory.
[$script, $media, $out] = $argv;
if (!mkdir($out, 0700)) throw new RuntimeException('New directory required');
$service = new AccurateClipper(timeout: 60);
$aligned = Interval::milliseconds(1000, 4000);
$inside = Interval::microseconds(1073000, 3073000);
$video = FFMpeg::create()->open($media.'/base.mkv');
$result = $video->clipAccurately($aligned, $out.'/video.mkv');
echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;

foreach ([
    ['base', $aligned, AccurateClipper::COPY_ONLY],
    ['base', $inside, AccurateClipper::AUTO],
    ['base', $aligned, AccurateClipper::REENCODE],
    ['video', Interval::milliseconds(0), AccurateClipper::COPY_ONLY],
    ['alternate', Interval::duration(1073, 2000, 1000), AccurateClipper::AUTO],
    ['2997', Interval::ticks(25025, 80080, 30000), AccurateClipper::AUTO],
    ['multi', Interval::milliseconds(0, 4000), AccurateClipper::REENCODE],
    ['base', Interval::milliseconds(1080, 1120), AccurateClipper::AUTO],
    ['pcm', Interval::microseconds(1000001, 3000001), AccurateClipper::AUTO],
    ['positive', $aligned, AccurateClipper::AUTO],
    ['open', $aligned, AccurateClipper::AUTO],
] as $i => [$name, $range, $policy]) {
    $result = $service->clip("$media/$name.mkv", "$out/$i.mkv", $range, $policy);
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
}

foreach (['random_access', 'cancelled', 'conflict'] as $expected) {
    $target = $expected === 'conflict' ? "$out/video.mkv" : "$out/rejected.mkv";
    try {
        $service->clip("$media/base.mkv", $target, $inside,
            $expected === 'random_access' ? AccurateClipper::COPY_ONLY : AccurateClipper::AUTO,
            static fn(string $stage): bool => $expected !== 'cancelled' || $stage !== 'scan');
        throw new RuntimeException('Expected refusal');
    } catch (ClipException $e) {
        if ($e->report()['reason'] !== $expected) throw $e;
        echo json_encode($e->report(), JSON_THROW_ON_ERROR), PHP_EOL;
    }
}
