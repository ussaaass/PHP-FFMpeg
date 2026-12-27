<?php

declare(strict_types=1);

use Aws\Exception\AwsException;

require $argv[1];
require __DIR__.'/rustfs-client.php';

$client = rustfsClient();
$base = 'f25-'.rustfsRunId();
$media = ['Bucket' => $base.'-media'];
try {
    switch ($argv[2]) {
        case 'setup':
            $client->createBucket($media);
            $client->putBucketVersioning($media + ['VersioningConfiguration' => ['Status' => 'Enabled']]);
            $client->createBucket(['Bucket' => $base.'-transfer']);
            break;
        case 'mutate-after-head':
            if (!in_array($argv[3], ['head-replaced', 'head-missing', 'm29-mp', 'm30-mp'], true)) exit(2);
            $target = ['Bucket' => $base.'-transfer', 'Key' => rustfsRunId().'/'.$argv[3]];
            $previous = $client->headObject($target);
            if (in_array($argv[3], ['head-replaced', 'm29-mp'], true)) {
                $client->putObject($target + ['IfMatch' => $previous['ETag'], 'Body' => str_repeat('x', (int) $previous['ContentLength']),
                    'Metadata' => $previous['Metadata']]);
            } else {
                $client->deleteObject($target);
            }
            break;
        case 'pointer':
            $pointer = $client->getObject($media + ['Key' => 'assets/demo/current.json']);
            rustfsRecord(['pointer' => json_decode((string) $pointer['Body'], true, 32, JSON_THROW_ON_ERROR),
                'etag' => $pointer['ETag'], 'versionId' => $pointer['VersionId']]);
            break;
        case 'multipart-fault':
            if (!in_array($argv[3] ?? '', ['m17', 'm18'], true)) exit(2);
            $target = ['Bucket' => $base.'-transfer', 'Key' => rustfsRunId().'/'.$argv[3]];
            $matches = [];
            foreach ($client->getPaginator('ListMultipartUploads', ['Bucket' => $target['Bucket'], 'Prefix' => $target['Key']]) as $page) {
                foreach ($page['Uploads'] ?? [] as $upload) if ($upload['Key'] === $target['Key']) $matches[] = $upload['UploadId'];
            }
            if (count($matches) !== 1) throw new LogicException('Expected one fixture upload');
            $owned = $target + ['UploadId' => $matches[0]];
            if ($argv[3] === 'm17') {
                $result = $client->abortMultipartUpload($owned);
            } else {
                $body = str_repeat('R', 5242880);
                $result = $client->uploadPart($owned + ['PartNumber' => 1, 'Body' => $body,
                    'ChecksumSHA256' => base64_encode(hash('sha256', $body, true))]);
            }
            rustfsRecord(['case' => $argv[3], 'uploadIdHash' => hash('sha256', $matches[0])] + rustfsResult($result));
            break;
        case 'snapshot':
            $directory = $argv[3];
            foreach ($client->getPaginator('ListObjectsV2', $media) as $page) {
                foreach ($page['Contents'] ?? [] as $entry) {
                    $key = $entry['Key'];
                    if (!str_starts_with($key, 'assets/demo/')) throw new LogicException('Unexpected fixture key');
                    $result = $client->getObject($media + ['Key' => $key, '@http' => ['stream' => true]]);
                    $path = $directory.'/'.hash('sha256', $key);
                    $body = $result['Body'];
                    $out = fopen($path, 'xb');
                    try {
                        while (!$body->eof()) {
                            $chunk = $body->read(65536);
                            if (($chunk === '' && !$body->eof()) || fwrite($out, $chunk) !== strlen($chunk)) {
                                throw new RuntimeException('Could not copy fixture object');
                            }
                        }
                    } finally {
                        fclose($out);
                        $body->close();
                    }
                    file_put_contents($path.'.json', json_encode(['ETag' => $result['ETag'],
                        'x-amz-version-id' => $result['VersionId'], 'x-amz-meta-ffmpeg-upload' => $result['Metadata']['ffmpeg-upload'] ?? null], JSON_THROW_ON_ERROR));
                }
            }
            break;
        case 'inventory':
            foreach (['', '-versions', '-media', '-transfer'] as $suffix) {
                $bucket = ['Bucket' => $base.$suffix];
                $counts = ['objects' => 0, 'versions' => 0, 'deleteMarkers' => 0, 'uploads' => 0, 'bytes' => 0];
                foreach ($client->getPaginator('ListObjectsV2', $bucket) as $page) {
                    $counts['objects'] += count($page['Contents'] ?? []);
                    $counts['bytes'] += array_sum(array_column($page['Contents'] ?? [], 'Size'));
                }
                foreach ($client->getPaginator('ListObjectVersions', $bucket) as $page) {
                    $counts['versions'] += count($page['Versions'] ?? []);
                    $counts['deleteMarkers'] += count($page['DeleteMarkers'] ?? []);
                }
                foreach ($client->getPaginator('ListMultipartUploads', $bucket) as $page) {
                    $counts['uploads'] += count($page['Uploads'] ?? []);
                }
                rustfsRecord(['bucket' => $suffix] + $counts);
            }
            break;
        default:
            exit(2);
    }
} catch (AwsException $error) {
    rustfsRecord(['error' => $error->getAwsErrorCode(), 'http' => $error->getStatusCode()]);
    exit(1);
}
