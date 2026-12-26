<?php

declare(strict_types=1);

use FFMpeg\Capabilities\FFMpegCapabilities;
use FFMpeg\Inspection\VideoQualityComparator;

// Run synchronous F01/F17 under the same cancellable supervisor as media tools.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) return;
require $argv[1];
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () { throw new RuntimeException('Stopped'); });
}
try {
    $result = $argv[2] === 'trial'
        ? (new FFMpegCapabilities(['ffmpeg'], (float) $argv[3]))->videoTrials(array_slice($argv, 4))
        : (new VideoQualityComparator('ffprobe', 'ffmpeg', (float) $argv[3]))->compare($argv[4], $argv[5], 1000);
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    exit(1);
}
