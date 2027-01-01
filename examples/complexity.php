<?php
declare(strict_types=1);

use FFMpeg\Ladder\{ComplexityAnalyzer, MeasuredLadder};

require dirname(__DIR__).'/vendor/autoload.php';

if ($argc !== 2 && $argc !== 4) {
    fwrite(STDERR, "php examples/complexity.php /absolute/title.mp4 [/absolute/report.json TRUSTED_SHA256]\n");
    exit(2);
}
$analysis = (new ComplexityAnalyzer(timeout:60))->analyze($argv[1]);
$windows = $analysis['sampling']['windows'] ?? [];
$trial = null;
if ($analysis['complete'] && $argc === 4) {
    // The expected digest must come from an independent trusted inventory.
    $file = $argv[2];
    $raw = str_starts_with($file,'/') && realpath($file) === $file && is_file($file)
        ? @file_get_contents($file,false,null,0,1048577) : false;
    $trial = (new MeasuredLadder())->evaluate($analysis, $raw ?: '', $argv[3]);
}
$decision = 'manual_review';
if (($trial['evidenceComplete'] ?? false) && $trial['candidateBps'] !== null) {
    $decision = 'review_experimental_comparison';
}
echo json_encode(compact('analysis','windows','trial','decision'), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
exit(!$analysis['complete'] || ($trial && $trial['reason'] !== null) ? 1 : 0);
