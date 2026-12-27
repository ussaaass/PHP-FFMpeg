<?php

declare(strict_types=1);

use FFMpeg\FFMpeg;
use FFMpeg\Waveform\PeakOptions;
use FFMpeg\Waveform\PeakWindow;
use FFMpeg\Waveform\WaveformPeaks;

require dirname(__DIR__).'/vendor/autoload.php';

if ($argc < 3 || !in_array($argv[1], ['stream', 'collect', 'first'], true)) {
    fwrite(STDERR, "Usage / 用法: php examples/f08.php stream|collect|first FILE [WINDOWS_PER_SECOND] [STREAM_INDEX]\n");
    exit(2);
}

[, $mode, $file] = $argv;
$emit = static function (array $row): void {
    echo json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
};

try {
    $resolution = filter_var($argv[3] ?? '100', FILTER_VALIDATE_INT);
    $track = isset($argv[4]) ? filter_var($argv[4], FILTER_VALIDATE_INT) : null;
    if ($resolution === false || $track === false) {
        throw new InvalidArgumentException('Expected an integer resolution and optional stream index.');
    }
    $options = PeakOptions::perSecond($resolution, $track, timeoutSeconds: 1800);
    // Open as Audio/Video for the usual media API, or use the standalone bounded probe for long inputs.
    $peaks = $mode === 'stream' ? WaveformPeaks::open($file, $options) : FFMpeg::create()->open($file)->waveformPeaks($options);
    if ($mode === 'collect') {
        $emit($peaks->collect());
        exit(0);
    }
    $emit(['type' => 'metadata', 'data' => $peaks->metadata()]);
    $summary = $peaks->consume(static function (PeakWindow $window) use ($mode, $emit): bool {
        $emit(['type' => 'window', 'data' => $window]);
        return $mode !== 'first';
    });
    $emit($summary === null ? ['type' => 'stopped', 'complete' => false] : ['type' => 'summary', 'data' => $summary]);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
