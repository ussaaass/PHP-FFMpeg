<?php

declare(strict_types=1);

namespace FFMpeg\Storage {
    // Inject only in this fixture process, leaving the production filesystem implementation intact.
    function rename(string $source, string $target): bool
    {
        if (($GLOBALS['fault'] ?? '') === 'checkpoint-write' && is_file($source)) {
            $text = file_get_contents($source);
            if (str_contains($text, '"state":"verifying"')) {
                return false;
            }
        }
        return \rename($source, $target);
    }
}

namespace {
    require dirname(__DIR__, 4).'/vendor/autoload.php';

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
    echo json_encode(['pid' => getmypid(), 'state' => $status->state(), 'attempt' => $status->attempt(),
        'revision' => $status->revision(), 'parts' => $status->confirmedParts(), 'object' => $status->verifiedObject(),
        'reason' => $reason, 'metrics' => $metrics, 'phpPeakBytes' => memory_get_peak_usage(true)]), PHP_EOL;
    exit($exit);
}
