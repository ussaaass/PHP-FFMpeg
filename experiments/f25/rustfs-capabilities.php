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
rustfsRecord(['case' => 'S01', 'imageTag' => getenv('F25_LIVE_PORT') === '19045' ? 'rustfs/rustfs:1.0.4' : 'rustfs/rustfs:1.1.0']);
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
    $run('S22-suspend-state', 'GetBucketVersioning', ['Bucket' => $versioned]);
    $run('S25-suspended-put', 'PutObject', $version + ['Body' => $old]);
    $run('S25-suspended-head', 'HeadObject', $version);
}

$must = static function (string $case, int $status, ?string $error = null) use (&$observations): array {
    $row = $observations[$case] ?? [];
    if (($row['http'] ?? null) !== $status || ($row['error'] ?? null) !== $error) {
        throw new LogicException('Required capability failed: '.$case);
    }
    return $row['sdk'] ?? [];
};
$bodyMatches = static function (string $case, int $status, string $body, ?string $range = null) use ($must): void {
    $sdk = $must($case, $status);
    if (($sdk['bodySha256'] ?? null) !== hash('sha256', $body) || ($sdk['ContentRange'] ?? null) !== $range) {
        throw new LogicException('Capability response body or range mismatch: '.$case);
    }
};
$must('S09', 200);
$must('S12', 412, 'PreconditionFailed');
$bodyMatches('S12-state', 200, $old);
$must('S11', 412, 'PreconditionFailed');
$bodyMatches('S11-state', 200, $old);
$must('S10/S33', 200);
$bodyMatches('S10-state', 200, $new);
foreach (['first', 'competing', 'abort'] as $label) {
    $must('S13-'.$label, 200);
    $upload = $must('S14/S19-'.$label, 200);
    $list = $must('S15/S20-'.$label, 200);
    $expectedBody = $label === 'competing' ? $new : $old;
    $row = $list['Parts'][0] ?? [];
    if (count($list['Parts'] ?? []) !== 1 || ($row['PartNumber'] ?? null) !== 1
        || (int) ($row['Size'] ?? -1) !== strlen($expectedBody) || ($row['ETag'] ?? null) !== ($upload['ETag'] ?? '')
        || (isset($row['ChecksumSHA256']) && $row['ChecksumSHA256'] !== ($upload['ChecksumSHA256'] ?? null))
        || ($upload['ChecksumSHA256'] ?? null) !== base64_encode(hash('sha256', $expectedBody, true))) {
        throw new LogicException('Unexpected part listing or receipt: '.$label);
    }
    rustfsRecord(['case' => 'S20-list-checksum', 'label' => $label,
        'classification' => isset($row['ChecksumSHA256']) ? 'strict_supported' : 'strict_unsupported']);
}
$must('S16/S17-first', 200);
$must('S16/S17-competing', 412, 'PreconditionFailed');
$must('S18-abort', 204);
$must('S35-first', 404, 'NoSuchUpload');
$must('S35-competing', 200);
$must('S35-abort', 404, 'NoSuchUpload');
$bodyMatches('S20-object', 200, $old);
$must('S21/S25', 200);
$unversioned = $must('S25-unversioned', 200);
$must('S22', 200);
$must('S22-suspend', 200);
$must('S25-suspended-put', 200);
$first = $must('S23-first', 200);
$same = $must('S34-same-content', 200);
$latest = $must('S23-latest', 200);
$versions = [$first['VersionId'] ?? '', $same['VersionId'] ?? '', $latest['VersionId'] ?? ''];
if (($must('S22-state', 200)['Status'] ?? null) !== 'Enabled'
    || ($must('S22-suspend-state', 200)['Status'] ?? null) !== 'Suspended' || isset($unversioned['VersionId'])
    || !in_array($must('S25-suspended-head', 200)['VersionId'] ?? null, [null, 'null'], true)
    || count(array_unique($versions)) !== 3 || in_array('', $versions, true) || in_array('null', $versions, true)
    || ($must('S24', 200)['VersionId'] ?? null) !== $versions[0]
    || ($must('S30', 206)['VersionId'] ?? null) !== $versions[0]) {
    throw new LogicException('Unexpected version state');
}
$bodyMatches('S24', 200, $old);
$bodyMatches('S30', 206, substr($old, 0, 4), 'bytes 0-3/36');
$bodyMatches('S26/S27', 206, substr($new, 0, 4), 'bytes 0-3/36');
$bodyMatches('S29-match', 206, substr($new, 0, 4), 'bytes 0-3/36');
$must('S28', 416, 'InvalidRange');
$must('S29-mismatch', 412, 'PreconditionFailed');
rustfsRecord(['case' => 'E009-classification', 'classification' => $ifRangeResult['http'] === 206
    ? 'expected_unsupported' : 'capability_changed']);

for ($round = 1; $round <= 20; ++$round) {
    $target = ['Bucket' => $bucket, 'Key' => $id.'/race-'.$round];
    $condition = ['IfNoneMatch' => '*'];
    if ($round > 5) {
        $base = $run('S32-base-'.$round, 'PutObject', $target + ['Body' => 'initial']);
        $baseline = rustfsResult($client->getObject($target));
        if (!is_string($base['ETag'] ?? null) || $baseline['sdk']['ETag'] !== $base['ETag']
            || $baseline['sdk']['bodySha256'] !== hash('sha256', 'initial')) {
            throw new LogicException('Conditional PUT baseline failed');
        }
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
    $range = rustfsResult($client->getObject($target + ['Range' => 'bytes=6-7', 'IfMatch' => $final['sdk']['ETag']]));
    rustfsRecord(['case' => 'S32', 'round' => $round, 'condition' => $condition, 'writers' => $outcomes, 'final' => $final, 'range' => $range]);
    $winners = array_keys(array_filter($outcomes, static fn (array $outcome) => $outcome['http'] === 200));
    $losers = array_filter($outcomes, static fn (array $outcome) => $outcome['http'] === 412);
    if (count($winners) !== 1 || count($losers) !== $count - 1 || isset($final['sdk']['VersionId'])
        || $final['sdk']['ETag'] !== $outcomes[$winners[0]]['sdk']['ETag'] || $range['http'] !== 206
        || $range['sdk']['ContentRange'] !== 'bytes 6-7/8' || $range['sdk']['bodySha256'] !== hash('sha256', '-'.$winners[0])
        || $final['sdk']['bodySha256'] !== hash('sha256', 'writer-'.$winners[0])) {
        throw new LogicException('Unexpected conditional PUT race outcome');
    }
}
rustfsRecord(['case' => 'S32-summary', 'rounds' => $round - 1, 'classification' => 'passed']);
