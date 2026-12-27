<?php

declare(strict_types=1);

use Aws\Exception\AwsException;
use GuzzleHttp\Promise\Utils;

require $argv[1];
require __DIR__.'/rustfs-client.php';

$id = rustfsRunId();
$client = rustfsClient();
$bucket = ['Bucket' => 'f25-'.$id];
$observe = static function (callable $send): array {
    try {
        return rustfsResult($send());
    } catch (AwsException $error) {
        return ['http' => $error->getStatusCode(), 'error' => $error->getAwsErrorCode()];
    }
};
for ($round = 1; $round <= 5; ++$round) {
    $versioned = $round % 2 === 0;
    $target = ['Bucket' => $bucket['Bucket'].($versioned ? '-versions' : ''), 'Key' => $id.'/complete-race-'.$round];
    $commands = [];
    $digests = [];
    $sessions = [];
    foreach ([1, 2, 3] as $writer) {
        $session = $client->createMultipartUpload($target + ['ChecksumAlgorithm' => 'SHA256']);
        $owned = $target + ['UploadId' => $session['UploadId']];
        $sessions[$writer] = $owned;
        $body = 'writer-'.$writer;
        $digests[$writer] = hash('sha256', $body);
        $sum = base64_encode(hash('sha256', $body, true));
        if ($round === 1 && $writer === 1) {
            $wrongChecksum = $observe(fn () => $client->uploadPart($owned + [
                'PartNumber' => 1, 'Body' => $body, 'ChecksumSHA256' => base64_encode(str_repeat('x', 32))]));
            rustfsRecord(['case' => 'S19-wrong-checksum'] + $wrongChecksum);
            if ($wrongChecksum['http'] !== 400) throw new LogicException('Incorrect checksum was not rejected as expected');
        }
        $part = $client->uploadPart($owned + ['PartNumber' => 1, 'Body' => $body, 'ChecksumSHA256' => $sum]);
        $commands[$writer] = $client->getCommand('CompleteMultipartUpload', $owned + ['IfNoneMatch' => '*',
            'MultipartUpload' => ['Parts' => [['PartNumber' => 1, 'ETag' => $part['ETag'], 'ChecksumSHA256' => $sum]]]]);
    }
    $promises = array_map(static fn ($command) => $client->executeAsync($command), $commands);
    $outcomes = [];
    $winners = [];
    foreach (Utils::settle($promises)->wait() as $writer => $outcome) {
        $outcomes[$writer] = $observe(static function () use ($outcome) {
            if ($outcome['state'] === 'fulfilled') return $outcome['value'];
            throw $outcome['reason'];
        });
        if ($outcomes[$writer]['http'] === 200) $winners[] = $writer;
    }
    $final = rustfsResult($client->getObject($target));
    $winnerMatches = count($winners) === 1 && $final['sdk']['bodySha256'] === $digests[$winners[0]];
    $version = $final['sdk']['VersionId'] ?? null;
    $range = rustfsResult($client->getObject($target + ($version === null ? [] : ['VersionId' => $version])
        + ['Range' => 'bytes=6-7', 'IfMatch' => $final['sdk']['ETag']]));
    rustfsRecord(['case' => 'conditional-complete-race', 'round' => $round, 'writers' => $outcomes,
        'winners' => $winners, 'final' => $final, 'range' => $range, 'winnerMatches' => $winnerMatches]);
    $statuses = array_column($outcomes, 'http');
    sort($statuses);
    if (!$winnerMatches || $statuses !== [200, 412, 412] || $versioned !== ($version !== null)
        || $version !== ($outcomes[$winners[0]]['sdk']['VersionId'] ?? null)
        || $range['http'] !== 206 || $range['sdk']['ContentRange'] !== 'bytes 6-7/8'
        || $range['sdk']['bodySha256'] !== hash('sha256', '-'.$winners[0])) {
        throw new LogicException('Unexpected conditional Complete race outcome');
    }
    foreach (array_diff_key($sessions, array_flip($winners)) as $owned) {
        $client->abortMultipartUpload($owned);
    }
}
rustfsRecord(['case' => 'conditional-complete-summary', 'rounds' => $round - 1]);

$target = $bucket + ['Key' => $id.'/aba'];
$encode = static fn (string $version, int $revision) => json_encode(['version' => $version, 'revision' => $revision,
    'commit' => bin2hex(random_bytes(32))], JSON_THROW_ON_ERROR);
$a = $client->putObject($target + ['IfNoneMatch' => '*', 'Body' => $encode('A', 1)]);
$b = $client->putObject($target + ['IfMatch' => $a['ETag'], 'Body' => $encode('B', 2)]);
$back = $encode('A', 3);
$again = $client->putObject($target + ['IfMatch' => $b['ETag'], 'Body' => $back]);
$stale = $observe(fn () => $client->putObject($target + ['IfMatch' => $a['ETag'], 'Body' => $encode('C', 4)]));
$final = rustfsResult($client->getObject($target));
$rollbackMatches = $final['sdk']['bodySha256'] === hash('sha256', $back);
rustfsRecord(['case' => 'ABA', 'a' => $a['ETag'], 'b' => $b['ETag'], 'rollback' => $again['ETag'], 'stale' => $stale,
    'rollbackBody' => json_decode($back, true, 8, JSON_THROW_ON_ERROR), 'final' => $final,
    'rollbackMatches' => $rollbackMatches]);
if ($stale['http'] !== 412 || !$rollbackMatches || $again['ETag'] === $a['ETag']) throw new LogicException('Stale pointer update was not fenced');
