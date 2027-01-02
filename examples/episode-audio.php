<?php
declare(strict_types=1);

use FFMpeg\AudioFingerprint\{Generator, Matcher};
use FFMpeg\Episodes\AudioSegments;

require __DIR__.'/../vendor/autoload.php';
try {
    if ($argc !== 3 || !in_array($argv[1], ['prepare','suggest'], true)) {
        throw new InvalidArgumentException('prepare manifest.json | suggest saved.json');
    }
    $service = new AudioSegments(new Generator(getenv('FPCALC') ?: 'fpcalc'),
        new Matcher(getenv('AUDIO_MATCH') ?: 'ffmpeg-audio-match'));
    $rows = json_decode(file_get_contents($argv[2], false, null, 0, 2097152), true, 12, JSON_THROW_ON_ERROR);
    $stop = static fn(): bool => is_file('cancel.flag');
    $start = hrtime(true);
    $cost = [];
    if ($argv[1] === 'prepare') {
        foreach ($rows as $i=>$row) $rows[$i]['path'] = realpath($row['path']);
        $result = $service->prepare($rows, 300, $stop, $cost);
    } else {
        $result = $service->suggest($rows, 60, $stop);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
    fwrite(STDERR, json_encode(['ns'=>hrtime(true)-$start,'peak'=>memory_get_peak_usage(true),'windows'=>$cost], JSON_THROW_ON_ERROR).PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
