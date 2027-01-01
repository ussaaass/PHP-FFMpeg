<?php
declare(strict_types=1);

use FFMpeg\Inspection\ColorInspector;

require dirname(__DIR__).'/vendor/autoload.php';

$mode = $argv[2] ?? ColorInspector::FULL;
if (!isset($argv[1]) || !in_array($mode, [ColorInspector::QUICK, ColorInspector::FULL], true)) {
    fwrite(STDERR, "php examples/color-inspection.php /absolute/local/file.mp4 [quick|full]\n");
    exit(2);
}
$inspector = new ColorInspector(timeout: 60);
$report = $inspector->inspect($argv[1], $mode);
$stream = $report['facts']['stream'];
$verified = $report['status'] === 'verified';
// Example business policy: even verified HDR goes to an operator in an SDR-only workflow.
$decision = [
    'signal' => $report['signal'],
    'depth' => $report['facts']['bitDepth'] ?? null,
    'primaries' => $stream['color_primaries'] ?? null,
    'matrix' => $stream['color_space'] ?? null,
    'transfer' => $stream['color_transfer'] ?? null,
    'verified' => $verified,
    'reason' => $report['reason'],
    'manualReview' => !$verified || $report['signal'] !== 'SDR',
];
echo json_encode(compact('decision','report'), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
exit(in_array($report['status'], ['declared','verified'], true) ? 0 : 1);
