<?php

declare(strict_types=1);

use Aws\Exception\AwsException;
use Composer\InstalledVersions;
use GuzzleHttp\Promise\Utils;

require $argv[1];
require __DIR__.'/rustfs-client.php';

$client = rustfsClient();
$id = rustfsRunId();
$bucket = 'f25-'.$id;
$versioned = $bucket.'-versions';
$key = $id.'/object';
$old = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
$new = strrev($old);
$observations = [];

$run = static function (string $case, string $operation, array $args) use ($client, &$observations) {
    try {
        $result = $client->execute($client->getCommand($operation, $args));
        $record = rustfsResult($result);
    } catch (AwsException $error) {
        $result = null;
        $record = ['http' => $error->getStatusCode(), 'error' => $error->getAwsErrorCode(), 'exception' => get_class($error)];
    }
    $observations[$case] = $record;
    rustfsRecord(['case' => $case, 'operation' => $operation] + $record);
    return $result;
};
$send = static fn (string $case, string $op, array $args = []) => $run($case, $op, $args + ['Bucket' => $bucket]);
$object = ['Key' => $key];
rustfsRecord(['case' => 'S01', 'imageTag' => 'rustfs/rustfs:1.0.4']);
rustfsRecord(['case' => 'S02', 'php' => PHP_VERSION, 'curl' => curl_version()['version'],
    'sdkVersion' => Aws\Sdk::VERSION, 'guzzle' => InstalledVersions::getPrettyVersion('guzzlehttp/guzzle')]);
if ($send('setup', 'CreateBucket') === null) exit(2);
$written = $send('S03', 'PutObject', $object + ['Body' => $old, 'Metadata' => ['f25-probe' => 'stored']]);
$head = $send('S04/S06/S07/S08/S31', 'HeadObject', $object);
$send('S05/S31', 'GetObject', $object);
if ($written === null || $head === null || !is_string($head['ETag'])) exit(2);
$createKey = ['Key' => $id.'/create'];
$send('S09', 'PutObject', $createKey + ['Body' => $old, 'IfNoneMatch' => '*']);
$send('S12', 'PutObject', $createKey + ['Body' => $new, 'IfNoneMatch' => '*']);
$send('S12-state', 'GetObject', $createKey);
$send('S11', 'PutObject', $object + ['Body' => 'must-not-overwrite', 'IfMatch' => '"wrong"']);
$send('S11-state', 'GetObject', $object);
$updated = $send('S10/S33', 'PutObject', $object + ['Body' => $new, 'IfMatch' => $head['ETag']]);
$send('S10-state', 'GetObject', $object);
if ($updated === null || !is_string($updated['ETag'])) exit(2);

$multipart = ['Key' => $id.'/multipart'];
$prepare = static function (array $target, string $label, string $body) use ($send): ?array {
    $created = $send('S13'.$label, 'CreateMultipartUpload', $target + ['ChecksumAlgorithm' => 'SHA256']);
    if ($created === null) return null;
    $owned = $target + ['UploadId' => $created['UploadId']];
    $checksum = base64_encode(hash('sha256', $body, true));
    $part = $send('S14/S19'.$label, 'UploadPart', $owned + ['PartNumber' => 1, 'Body' => $body, 'ChecksumSHA256' => $checksum]);
    $send('S15/S20'.$label, 'ListParts', $owned);
    return [$owned, $part, $checksum];
};
foreach (['-first' => $old, '-competing' => $new, '-abort' => $old] as $label => $content) {
    $prepared = $prepare($multipart, $label, $content);
    if ($prepared === null) continue;
    [$owned, $part, $checksum] = $prepared;
    if ($label === '-abort' || $part === null) {
        $send('S18'.$label, 'AbortMultipartUpload', $owned);
    } else {
        $send('S16/S17'.$label, 'CompleteMultipartUpload', $owned + ['IfNoneMatch' => '*',
            'MultipartUpload' => ['Parts' => [['PartNumber' => 1, 'ETag' => $part['ETag'], 'ChecksumSHA256' => $checksum]]]]);
    }
    $send('S35'.$label, 'ListParts', $owned);
}
$send('S20-object', 'GetObject', $multipart + ['ChecksumMode' => 'ENABLED']);
$send('S21/S25', 'GetBucketVersioning');
$send('S25-unversioned', 'HeadObject', $object);
$send('S26/S27', 'GetObject', $object + ['Range' => 'bytes=0-3']);
$send('S28', 'GetObject', $object + ['Range' => 'bytes=1000-1001']);
$send('S29-match', 'GetObject', $object + ['Range' => 'bytes=0-3', 'IfMatch' => $updated['ETag']]);
$send('S29-mismatch', 'GetObject', $object + ['Range' => 'bytes=0-3', 'IfMatch' => '"wrong"']);
$condition = '"wrong"';
$ifRange = rustfsClient(static function ($request, array $options, $http) use ($condition) {
    $request = $request->withHeader('If-Range', $condition);
    rustfsRecord(['case' => 'E009-request', 'ifRange' => $request->getHeaderLine('If-Range'), 'range' => $request->getHeaderLine('Range')]);
    return $http($request, $options);
});
try {
    $ifRangeResult = rustfsResult($ifRange->getObject($object + ['Bucket' => $bucket, 'Range' => 'bytes=0-3']));
} catch (AwsException $error) {
    $ifRangeResult = ['http' => $error->getStatusCode(), 'error' => $error->getAwsErrorCode()];
}
rustfsRecord(['case' => 'E009-control', 'operation' => 'GetObject'] + $ifRangeResult);

$version = ['Bucket' => $versioned, 'Key' => $key];
if ($run('setup-versioned', 'CreateBucket', ['Bucket' => $versioned]) !== null) {
    $run('S22', 'PutBucketVersioning', ['Bucket' => $versioned, 'VersioningConfiguration' => ['Status' => 'Enabled']]);
    $run('S22-state', 'GetBucketVersioning', ['Bucket' => $versioned]);
    $v1 = $run('S23-first', 'PutObject', $version + ['Body' => $old]);
    $run('S34-same-content', 'PutObject', $version + ['Body' => $old]);
    $run('S23-latest', 'PutObject', $version + ['Body' => $new]);
    if (is_string($v1['VersionId'] ?? null)) {
        $pinned = $version + ['VersionId' => $v1['VersionId']];
        $run('S24', 'GetObject', $pinned);
        $run('S30', 'GetObject', $pinned + ['Range' => 'bytes=0-3', 'IfMatch' => $v1['ETag']]);
    }
    $run('S22-suspend', 'PutBucketVersioning', ['Bucket' => $versioned, 'VersioningConfiguration' => ['Status' => 'Suspended']]);
    $run('S25-suspended-put', 'PutObject', $version + ['Body' => $old]);
    $run('S25-suspended-head', 'HeadObject', $version);
}

for ($round = 1; $round <= 20; ++$round) {
    $target = ['Bucket' => $bucket, 'Key' => $id.'/race-'.$round];
    $condition = ['IfNoneMatch' => '*'];
    if ($round > 5) {
        $base = $run('S32-base-'.$round, 'PutObject', $target + ['Body' => 'initial']);
        if ($base === null) continue;
        $condition = ['IfMatch' => $base['ETag']];
    }
    $requests = [];
    $count = $round > 15 ? 3 : 2;
    for ($writer = 1; $writer <= $count; ++$writer) {
        $requests[$writer] = $client->executeAsync($client->getCommand('PutObject', $target + $condition + ['Body' => 'writer-'.$writer]));
    }
    $outcomes = [];
    foreach (Utils::settle($requests)->wait() as $writer => $outcome) {
        $error = $outcome['reason'] ?? null;
        $outcomes[$writer] = $outcome['state'] === 'fulfilled' ? rustfsResult($outcome['value']) :
            ['http' => $error instanceof AwsException ? $error->getStatusCode() : null,
                'error' => $error instanceof AwsException ? $error->getAwsErrorCode() : get_debug_type($error)];
    }
    $final = rustfsResult($client->getObject($target));
    rustfsRecord(['case' => 'S32', 'round' => $round, 'condition' => $condition, 'writers' => $outcomes, 'final' => $final]);
    $winners = array_keys(array_filter($outcomes, static fn (array $outcome) => $outcome['http'] === 200));
    $losers = array_filter($outcomes, static fn (array $outcome) => $outcome['http'] === 412);
    if (count($winners) !== 1 || count($losers) !== $count - 1
        || $final['sdk']['bodySha256'] !== hash('sha256', 'writer-'.$winners[0])) {
        throw new LogicException('Unexpected conditional PUT race outcome');
    }
}
