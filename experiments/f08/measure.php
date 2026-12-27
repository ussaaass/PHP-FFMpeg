<?php

declare(strict_types=1);

use FFMpeg\Waveform\PeakOptions;
use FFMpeg\Waveform\PeakWindow;
use FFMpeg\Waveform\WaveformPeaks;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $path, $resolution, $mode] = $argv;
$start = hrtime(true);
$peaks = WaveformPeaks::open($path, PeakOptions::perSecond((int) $resolution, timeoutSeconds: 600));
$first = null;
$run = $peaks->windows();
$collected = [];
foreach ($run as $window) {
    $first ??= hrtime(true);
    if ($mode === 'collect') {
        $collected[] = $window;
    }
}
$finish = hrtime(true);
$summary = $run->getReturn();
$stop = null;
$early = $peaks->consume(static function (PeakWindow $window) use (&$stop) {
    $stop = hrtime(true);
    return false;
});
if ($early !== null || $stop === null || $first === null) {
    throw new RuntimeException('Invalid benchmark input or early-stop result.');
}
echo json_encode($summary + [
    'seconds' => ($finish - $start) / 1e9,
    'firstSeconds' => ($first - $start) / 1e9,
    'cleanupSeconds' => (hrtime(true) - $stop) / 1e9,
    'phpPeakBytes' => memory_get_peak_usage(true),
    'retainedWindows' => count($collected),
    'phpVersion' => PHP_VERSION,
], JSON_THROW_ON_ERROR), "\n";
