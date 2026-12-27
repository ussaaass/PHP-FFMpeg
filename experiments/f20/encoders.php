<?php

declare(strict_types=1);

use FFMpeg\Capabilities\FFMpegCapabilities;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$backend = $argv[1] ?? 'all';
$groups = [
    'cpu' => ['libx264', 'libx265', 'libsvtav1'],
    'videotoolbox' => ['h264_videotoolbox', 'hevc_videotoolbox'],
];
foreach (['nvenc', 'amf', 'qsv', 'vaapi'] as $driver) {
    $groups[$driver] = ['h264_'.$driver, 'hevc_'.$driver, 'av1_'.$driver];
}
if (($backend !== 'all' && !isset($groups[$backend])) || $argc > (in_array($backend, ['vaapi', 'nvenc'], true) ? 3 : 2)) {
    fwrite(STDERR, "Usage: php encoders.php [all|cpu|videotoolbox|nvenc [index]|amf|qsv|vaapi [device]]\n");
    exit(2);
}

$device = $backend === 'vaapi' && isset($argv[2]) ? $argv[2] : '/dev/dri/renderD128';
$gpu = null;
if ($backend === 'nvenc' && isset($argv[2])) {
    $gpu = filter_var($argv[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
    if ($gpu === false) {
        fwrite(STDERR, "Expected a nonnegative GPU index.\n");
        exit(2);
    }
}
$names = $backend === 'all' ? array_merge(...array_values($groups)) : $groups[$backend];
$report = (new FFMpegCapabilities())->videoTrials($names, $device, $gpu);
$report['trials'] = array_column($report['video'], 8);
$report['trials'] = array_combine(array_keys($report['video']), $report['trials']);
$output = ['version' => $report['version'], 'architecture' => php_uname('m'), 'backend' => $backend];
if (in_array($backend, ['all', 'vaapi'], true)) {
    $output['vaapiDevice'] = $device;
}
$output['depths'] = $report['video'];
foreach ($report['video'] as $name => $depths) {
    $ten = $depths[10];
    if ($ten['status'] !== 'passed') {
        fwrite(STDERR, "Warning: $name 10-bit (".$ten['reason'].").\n");
    }
}
$output['trials'] = $report['trials'];
echo json_encode($output, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
$passed = in_array('passed', array_column(array_column($report['video'], 10), 'status'), true);
foreach ($report['trials'] as $encoder => $trial) {
    if ($trial['status'] === 'passed') {
        $passed = true;
        continue;
    }
    if ($trial['status'] === 'missing') {
        fwrite(STDERR, "Warning: FFmpeg does not list $encoder. Check the FFmpeg build.\n");
        continue;
    }
    fwrite(STDERR, sprintf("Warning: %s failed at %s (%s).\n", $encoder, $trial['stage'], $trial['reason']));
}
exit($passed ? 0 : 1);
