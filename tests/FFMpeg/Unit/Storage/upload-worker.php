<?php

declare(strict_types=1);

namespace {
    require dirname(__DIR__, 4).'/vendor/autoload.php';
    require __DIR__.'/checkpoint-fault.php';

    use FFMpeg\Storage\{MultipartUploader, ObjectTarget, UploadCheckpoint, UploadException, UploadOptions};
    use Tests\FFMpeg\Unit\Storage\FileObjectStorage;

    [$script, $root, $mode, $fault, $job, $bucket, $key, $scope, $partBytes, $threshold, $retries] = $argv;
    $GLOBALS['fault'] = $fault;
    $checkpoint = new UploadCheckpoint($root.'/private', $job, str_repeat('f25-test-key-', 4));
    $uploader = new MultipartUploader(new FileObjectStorage($root.'/remote', $fault, $scope),
        new UploadOptions((int) $threshold, (int) $partBytes, (int) $retries));
    $exit = 0;
    $metrics = [];
    $reason = null;
    try {
        $upload = $uploader->$mode($root.'/input', new ObjectTarget($bucket, $key), $checkpoint);
        $metrics = $upload->metrics();
        $exit = $upload->status()->state() === 'verified' ? 0 : 11;
    } catch (UploadException $error) {
        $reason = $error->reason();
        $metrics = $error->metrics();
        $exit = 10;
    }
    $status = $checkpoint->status();
    $path = $root.'/private/'.$job.'.json';
    $saved = is_file($path) ? file_get_contents($path) : '';
    $state = $saved === '' ? [] : json_decode(substr($saved, 65), true, 12, JSON_THROW_ON_ERROR);
    echo json_encode(['pid' => getmypid(), 'state' => $status->state(), 'attempt' => $status->attempt(),
        'revision' => $status->revision(), 'parts' => $status->confirmedParts(), 'object' => $status->verifiedObject(),
        'evidence' => $state['evidence'] ?? null, 'checkpointBytes' => strlen($saved),
        'reason' => $reason, 'metrics' => $metrics, 'phpPeakBytes' => memory_get_peak_usage(true)]), PHP_EOL;
    exit($exit);
}
