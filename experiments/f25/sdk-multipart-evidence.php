<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if ($argc !== 3 || !is_file($argv[1]) || !mkdir($argv[2], 0700)) exit(2);
umask(0077);
$bytes = 10485777;
$source = str_pad('', $bytes, 'local-multipart-replay');
$digest = hash('sha256', $source);
$key = bin2hex(random_bytes(32));
$invoke = static function (string $directory, string $operation, array $case) use ($argv, $key): array {
    $worker = new Process([PHP_BINARY, __DIR__.'/sdk-readback.php', $argv[1], $directory, $operation,
        json_encode($case, JSON_THROW_ON_ERROR), 'status-exit'], env: ['F25_HEAD_FIXTURE_KEY' => $key], timeout: 30);
    $worker->run();
    return [$worker->getExitCode(), json_decode($worker->getOutput(), true, 24, JSON_THROW_ON_ERROR)];
};

foreach ([false, true] as $omitChecksum) {
    $mode = $omitChecksum ? 'omitted' : 'present';
    $directory = $argv[2].'/'.$mode;
    mkdir($directory, 0700);
    file_put_contents($directory.'/source', $source);
    $pids = [];
    $submitted = 0;
    foreach (['upload', 'resume', 'resume'] as $attempt => $operation) {
        $case = ['stopHead' => 0, 'multipart' => true, 'partBytes' => 5242880, 'omitListChecksum' => $omitChecksum];
        [$exit, $result] = $invoke($directory, $operation, $case);
        $requests = $result['methods'];
        $partUploads = count(array_filter($requests, static fn (string $verb) => $verb === 'PUT'));
        $posts = count(array_filter($requests, static fn (string $verb) => $verb === 'POST'));
        $metrics = $result['metrics'];
        $submitted += $metrics['submittedBytes'];
        $expected = $omitChecksum || $attempt === 0 ? $bytes : 0;
        $expectedPosts = $attempt === 0 ? ($omitChecksum ? 1 : 2) : 0;
        if ($exit !== ($omitChecksum ? 10 : 0) || in_array($result['pid'], $pids, true)
            || $partUploads !== ($expected > 0 ? 3 : 0) || $posts !== $expectedPosts
            || $result['reason'] !== ($omitChecksum ? 'part_mismatch' : null)
            || $result['state'] !== ($omitChecksum ? 'uploading' : 'verified')
            || $result['returnedReceipt'] !== !$omitChecksum || $metrics['submittedBytes'] !== $expected
            || $metrics['readbackBytes'] !== ($omitChecksum ? 0 : $bytes)
            || $result['remoteSha256'] !== ($omitChecksum ? null : $digest)
            || in_array(100, array_column($result['progress'], 1), true) !== !$omitChecksum) {
            throw new LogicException('Unexpected multipart result: '.$mode.' attempt '.($attempt + 1));
        }
        $pids[] = $result['pid'];
        echo json_encode(['fixture' => $mode, 'attempt' => $attempt + 1, 'pid' => $result['pid'], 'partUploads' => $partUploads,
            'complete' => $posts - (int) ($attempt === 0), 'state' => $result['state'], 'reason' => $result['reason'],
            'metrics' => $metrics, 'remoteSha256' => $result['remoteSha256']], JSON_THROW_ON_ERROR), PHP_EOL;
    }
    echo json_encode(['fixture' => $mode, 'totalSubmittedBytes' => $submitted], JSON_THROW_ON_ERROR), PHP_EOL;
    $originalCheckpoint = hash_file('sha256', $directory.'/job.json');
    [$exit, $disabled] = $invoke($directory, 'resume', $case + ['disableMultipart' => true]);
    if ($omitChecksum) {
        if ($exit !== 10 || $disabled['reason'] !== 'unsupported_multipart' || $disabled['state'] !== 'uploading'
            || $disabled['methods'] !== [] || $originalCheckpoint !== hash_file('sha256', $directory.'/job.json')) {
            throw new LogicException('Disabling multipart mutated an uploading checkpoint');
        }
    } elseif ($exit !== 0 || $disabled['methods'] !== ['HEAD', 'GET', 'HEAD'] || !$disabled['returnedReceipt']
        || $disabled['metrics']['readbackBytes'] !== $bytes || $disabled['remoteSha256'] !== $digest) {
        throw new LogicException('Disabling multipart prevented read-only verification');
    }
    echo json_encode(['fixture' => $mode, 'disableAfter' => $disabled['state'], 'reason' => $disabled['reason'],
        'methods' => $disabled['methods']], JSON_THROW_ON_ERROR), PHP_EOL;
}

$fresh = $argv[2].'/disabled-fresh';
mkdir($fresh, 0700);
file_put_contents($fresh.'/source', $source);
[$exit, $disabled] = $invoke($fresh, 'upload', ['stopHead' => 0, 'multipart' => true,
    'partBytes' => 5242880, 'disableMultipart' => true]);
if ($exit !== 10 || $disabled['reason'] !== 'unsupported_multipart' || $disabled['state'] !== 'new'
    || $disabled['methods'] !== [] || $disabled['checkpointBytes'] !== 0) {
    throw new LogicException('Disabled multipart issued a new write or saved an intent');
}
echo json_encode(['fixture' => 'disabled-fresh', 'reason' => $disabled['reason'], 'methods' => $disabled['methods']], JSON_THROW_ON_ERROR), PHP_EOL;
