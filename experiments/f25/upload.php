<?php

declare(strict_types=1);

use FFMpeg\Storage\{MultipartUploader, ObjectTarget, S3ObjectStorage, UploadCheckpoint, UploadException};

require dirname(__DIR__, 2).'/vendor/autoload.php';

if ($argc !== 8 || !in_array($argv[1], ['upload', 'resume'], true)) {
    fwrite(STDERR, "Usage: php experiments/f25/upload.php upload|resume client-bootstrap.php source bucket key checkpoint-dir job-id\n");
    exit(2);
}

// The application bootstrap supplies its configured SDK client and checkpoint key.
[, $mode, $bootstrap, $source, $bucket, $key, $directory, $job] = $argv;
try {
    [$s3Client, $scope, $checkpointKey, $conditionalWrites] = require $bootstrap;
    $uploader = new MultipartUploader(new S3ObjectStorage($s3Client, $scope, $conditionalWrites));
    $checkpoint = new UploadCheckpoint($directory, $job, $checkpointKey);
    $result = $uploader->$mode($source, new ObjectTarget($bucket, $key), checkpoint: $checkpoint);
    $status = $result->status();
    echo json_encode(['state' => $status->state(), 'parts' => $status->confirmedParts(), 'metrics' => $result->metrics()], JSON_THROW_ON_ERROR), PHP_EOL;
    exit($status->state() === 'verified' ? 0 : 1);
} catch (UploadException $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, "Unable to configure object upload.\n");
    exit(2);
}
