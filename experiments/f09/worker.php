<?php

declare(strict_types=1);

use FFMpeg\Metadata\MetadataSanitizer;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $source, $target, $mode] = $argv;
$start = hrtime(true);
if ($mode === 'copy') {
    $process = proc_open(['ffmpeg', '-nostdin', '-v', 'error', '-n', '-i', $source, '-map', '0', '-c', 'copy', $target], [], $pipes);
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException('Baseline failed.');
    }
    $result = [];
} else {
    $result = (new MetadataSanitizer())->sanitize($source, $target)->jsonSerialize();
}
echo json_encode(['elapsed' => (hrtime(true) - $start) / 1e9, 'peak' => memory_get_peak_usage(true)] + $result, JSON_THROW_ON_ERROR), "\n";
