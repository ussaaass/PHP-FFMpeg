<?php

declare(strict_types=1);

use Aws\Exception\AwsException;
use FFMpeg\Storage\{ObjectRange, ObjectReader, ObjectReceipt, ObjectTarget, S3ObjectStorage, UploadException};

require $argv[1];
require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/rustfs-client.php';

$id = rustfsRunId();
$client = rustfsClient();
$storage = new S3ObjectStorage($client, $id, true, 60, true);
$reader = new ObjectReader($storage);
$source = $argv[2].'/size-16777215/source';
$size = filesize($source);
$key = $id.'/size-16777215';
$target = new ObjectTarget('f25-'.$id.'-transfer', $key);
$receipt = $storage->head($target);
if ($receipt === null || $receipt->bytes() !== $size) exit(2);
$ranges = [[0, 1], [$size - 1, 1], [947, 1], [2079, 1537], [5242879, 2], [5242875, 5242898],
    [0, $size], [0, $size + 1], [$size, 1]];
foreach ($ranges as [$offset, $length]) {
    $hash = hash_init('sha256');
    $seen = 0;
    $start = hrtime(true);
    try {
        $metrics = $reader->read($target, $receipt, new ObjectRange($offset, $length),
            static function ($chunk) use ($hash, &$seen): void { hash_update($hash, $chunk); $seen += strlen($chunk); });
        $sha = hash_final($hash);
        if ($seen !== $length || $sha !== hash('sha256', file_get_contents($source, false, null, $offset, $length))) {
            throw new LogicException('Independent range mismatch');
        }
        rustfsRecord(compact('offset', 'length', 'metrics', 'sha') + ['seconds' => (hrtime(true) - $start) / 1e9]);
    } catch (UploadException $error) {
        if ($offset + $length <= $size || $error->reason() !== 'range_bounds' || $seen !== 0) throw $error;
        rustfsRecord(compact('offset', 'length', 'seen') + ['reason' => $error->reason()]);
    }
}

// Use a real versioned multipart object made through the SDK; production upload qualification is separate.
$wire = [];
$client = rustfsClient(static function ($request, array $options, $http) use (&$wire) {
    $wire[] = ['method' => $request->getMethod(), 'ifMatch' => $request->getHeaderLine('If-Match'),
        'range' => $request->getHeaderLine('Range'), 'pinned' => str_contains($request->getUri()->getQuery(), 'versionId=')];
    return $http($request, $options);
});
$storage = new S3ObjectStorage($client, $id, true, 60, stableRanges: true, strictMultipart: false);
$reader = new ObjectReader($storage);
$args = ['Bucket' => 'f25-'.$id.'-media', 'Key' => $id.'/multipart-range-history'];
$target = new ObjectTarget($args['Bucket'], $args['Key']);
$partBytes = 5242880;
$payload = [str_repeat('A', $partBytes), str_repeat('B', $partBytes), str_repeat('C', 17)];
$body = implode('', $payload);
$size = strlen($body);
$owned = $args + ['UploadId' => $client->createMultipartUpload($args + ['ChecksumAlgorithm' => 'SHA256'])['UploadId']];
$parts = [];
foreach ($payload as $i => $data) {
    $part = ['PartNumber' => $i + 1, 'ChecksumSHA256' => base64_encode(hash('sha256', $data, true))];
    $uploaded = $client->uploadPart($owned + $part + ['Body' => $data]);
    if ($uploaded['ChecksumSHA256'] !== $part['ChecksumSHA256']) throw new LogicException('Fixture receipt mismatch');
    $parts[] = $part + ['ETag' => $uploaded['ETag']];
}
$completed = $client->completeMultipartUpload($owned + ['IfNoneMatch' => '*', 'MultipartUpload' => ['Parts' => $parts]]);
$receipt = $storage->head($target);
if ($receipt === null || $receipt->version() === null || $receipt->version() !== $completed['VersionId'] || $receipt->bytes() !== $size) {
    throw new LogicException('Multipart fixture version or size mismatch');
}
$client->putObject($args + ['IfMatch' => $receipt->etag(), 'Body' => 'new-version']);
foreach ([[0, 1], [$size - 1, 1], [$partBytes - 1, 2], [$partBytes - 3, $partBytes + 7],
    [2 * $partBytes, 17], [0, $size]] as [$offset, $length]) {
    $seen = 0;
    $hash = hash_init('sha256');
    $wire = [];
    $metrics = $reader->read($target, $receipt, new ObjectRange($offset, $length), static function (string $chunk) use ($hash, &$seen): void {
        $seen += strlen($chunk);
        hash_update($hash, $chunk);
    });
    $sha = hash_final($hash);
    if ($seen !== $length || $sha !== hash('sha256', substr($body, $offset, $length)) || $metrics['requests'] !== 1
        || $metrics['deliveredBytes'] !== $length || !$metrics['complete'] || count($wire) !== 1
        || $wire[0] !== ['method' => 'GET', 'ifMatch' => $receipt->etag(),
            'range' => 'bytes='.$offset.'-'.($offset + $length - 1), 'pinned' => true]) {
        throw new LogicException('Pinned multipart range mismatch');
    }
    rustfsRecord(['fixture' => 'multipart', 'version' => $receipt->version(), 'requests' => $wire] + compact('offset', 'length', 'metrics', 'sha'));
}
foreach (['stale-if-match', 'require-current', 'local-bounds'] as $case) {
    $expected = $case === 'stale-if-match' ? new ObjectReceipt($size, '"wrong"', $receipt->version(), null) : $receipt;
    $seen = 0;
    $wire = [];
    try {
        $reader->read($target, $expected, new ObjectRange($case === 'local-bounds' ? $size : 0, 1),
            static function (string $chunk) use (&$seen): void { $seen += strlen($chunk); }, null, $case === 'require-current');
        throw new LogicException('Unexpected range delivery');
    } catch (UploadException $error) {
        $actions = array_column($wire, 'method');
        $expectedActions = ['stale-if-match' => ['GET'], 'require-current' => ['HEAD'], 'local-bounds' => []];
        if ($seen !== 0 || $actions !== $expectedActions[$case]
            || $error->reason() !== ($case === 'local-bounds' ? 'range_bounds' : 'conflict')) throw $error;
        rustfsRecord(['fixture' => 'multipart', 'case' => $case, 'seen' => $seen, 'reason' => $error->reason(), 'requests' => $wire]);
    }
}
try {
    $client->getObject($args + ['Range' => 'bytes='.$size.'-'.$size, 'VersionId' => $receipt->version()]);
    throw new LogicException('Multipart fixture did not return 416');
} catch (AwsException $error) {
    if ($error->getStatusCode() !== 416 || $error->getAwsErrorCode() !== 'InvalidRange') throw $error;
    rustfsRecord(['fixture' => 'multipart', 'case' => 'wire-bounds', 'http' => 416, 'error' => $error->getAwsErrorCode()]);
}
$versioned = new ObjectTarget('f25-'.$id.'-media', $id.'/range-history');
$original = 'ABCDEFGHIJK';
$storage->put($versioned, $stream = GuzzleHttp\Psr7\Utils::streamFor($original)->detach(), strlen($original), hash('sha256', $original), bin2hex(random_bytes(32)));
fclose($stream);
$pinned = $storage->head($versioned);
if ($pinned === null || $pinned->version() === null) throw new LogicException('Version missing');
$client->putObject(['Bucket' => $versioned->bucket(), 'Key' => $versioned->key(), 'IfMatch' => $pinned->etag(), 'Body' => 'abcdefghijk']);
foreach ([false, true] as $requireCurrent) {
    $seen = '';
    try {
        $reader->read($versioned, $pinned, new ObjectRange(1, 5), static function ($chunk) use (&$seen): void {
            $seen .= $chunk;
        }, null, $requireCurrent);
        if ($requireCurrent || $seen !== 'BCDEF') throw new LogicException('Version mix');
        rustfsRecord(['pinned' => $pinned->version(), 'bytes' => strlen($seen), 'sha256' => hash('sha256', $seen)]);
    } catch (UploadException $error) {
        if (!$requireCurrent || $seen !== '' || $error->reason() !== 'conflict') throw $error;
        rustfsRecord(['requireCurrent' => true, 'bytes' => 0, 'reason' => $error->reason()]);
    }
}
