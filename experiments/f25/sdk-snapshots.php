<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

// Invoked through sdk-readback.php so both experiments exercise the same SDK transport fixture.
$cases = [
    'put-same' => [['commitVersion' => '1'], '1', 'verified'],
    'put-numeric-swap' => [['commitVersion' => '1'], '01', 'conflict'],
    'put-ordinary-swap' => [['commitVersion' => '1'], '2', 'conflict'],
    'multipart-same' => [['multipart' => true, 'commitVersion' => '1'], '1', 'verified'],
    'multipart-swap' => [['multipart' => true, 'commitVersion' => '1'], '2', 'conflict'],
    'put-commit-swap' => [['commitVersion' => '1', 'version' => '2'], null, 'conflict'],
    'multipart-commit-swap' => [['multipart' => true, 'commitVersion' => '1', 'version' => '2'], null, 'conflict'],
    'put-commit-etag-swap' => [['commitTag' => '"other"'], null, 'conflict'],
    'no-commit-version' => [[], '1', 'verified'],
    'unversioned' => [['version' => null], null, 'verified'],
    'service-null-version' => [['version' => 'null', 'commitVersion' => 'null'], 'null', 'verified'],
    'zero-swap' => [['version' => '0', 'commitVersion' => '0'], '00', 'conflict'],
    'lost-put' => [['commitLost' => true], '2', 'conflict'],
    'lost-complete' => [['multipart' => true, 'commitLost' => true], '2', 'conflict'],
    'commit-pinned-before-head' => [['multipart' => true, 'commitVersion' => '1', 'headUnavailable' => true], '2', 'conflict'],
    'stream-throw' => [['gets' => ['throw'], 'firstReason' => 'transport_error', 'firstBytes' => 7], '2', 'conflict'],
    'head-after-stream-timeout' => [['gets' => ['timeout'], 'timeout' => 1, 'firstReason' => 'transport_timeout'], '2', 'conflict'],
    'get-503' => [['gets' => [503], 'firstReason' => 'transport_error', 'firstBytes' => 0], '2', 'conflict'],
    'get-408' => [['gets' => [408], 'firstReason' => 'transport_error', 'firstBytes' => 0], '2', 'conflict'],
    'complete-commit-save-failure' => [['multipart' => true, 'commitVersion' => '1', 'commitSaveFails' => true], '1', 'verified'],
    'put-snapshot-save-failure' => [['commitVersion' => '1', 'snapshotSaveFails' => true], '2', 'conflict'],
];
$errors = $requests = 0;
$data = file_get_contents(dirname(__DIR__, 2).'/composer.json');
foreach ($cases as $name => [$case, $resumeVersion, $expected]) {
    $directory = $root.'/'.$name;
    mkdir($directory, 0700);
    file_put_contents($directory.'/source', $data);
    $invoke = static function (string $mode, array $options) use ($argv, $name, $directory, &$requests): array {
        $child = new Process([PHP_BINARY, __DIR__.'/sdk-readback.php', $argv[1], $directory, $mode,
            json_encode($options, JSON_THROW_ON_ERROR), 'status-exit'], timeout: 15);
        $child->run();
        $result = json_decode($child->getOutput(), true, 12, JSON_THROW_ON_ERROR);
        check($child->getExitCode() === ($result['reason'] !== null ? 10 : ($result['state'] === 'verified' ? 0 : 11)), 'worker exit code');
        echo json_encode(['case' => $name, 'mode' => $mode, 'exit' => $child->getExitCode()] + $result, JSON_THROW_ON_ERROR), PHP_EOL;
        $requests += count($result['methods']);
        return $result;
    };
    try {
        $multipart = $case['multipart'] ?? false;
        $commitOnly = $resumeVersion === null && $expected === 'conflict';
        $prefix = $multipart ? ['HEAD', 'POST', 'GET', 'PUT', 'GET', 'POST', 'HEAD'] : ['HEAD', 'PUT', 'HEAD'];
        $first = $invoke('upload', $case + ($commitOnly ? [] : ['gets' => ['short'], 'retries' => 0]));
        if ($commitOnly) {
            check($first['methods'] === $prefix && $first['state'] === 'conflict' && $first['object'] === null
                && $first['metrics']['readbackBytes'] === 0, 'commit evidence must constrain first HEAD');
            continue;
        }
        $resumeOptions = ['multipart' => $multipart];
        $initialVersion = array_key_exists('version', $case) ? $case['version'] : '1';
        if ($case['commitLost'] ?? false) {
            check($first['state'] === 'completion_unknown' && $first['evidence'] === null && $first['methods'] === array_slice($prefix, 0, -1), 'no response evidence after response loss');
            $first = $invoke('resume', $resumeOptions + ['gets' => ['short'], 'retries' => 0]);
            $prefix = ['HEAD'];
        }
        if ($case['commitSaveFails'] ?? false) {
            check($first['reason'] === 'checkpoint_io' && $first['state'] === 'completing' && $first['evidence'] === null
                && $first['methods'] === array_slice($prefix, 0, -1)
                && file_get_contents($directory.'/previous') === file_get_contents($directory.'/job.json'), 'failed commit save retains previous intent and makes no GET');
        } elseif ($case['snapshotSaveFails'] ?? false) {
            check($first['reason'] === 'checkpoint_io' && $first['state'] === 'verifying'
                && $first['evidence'] === ['etag' => '"same"', 'version' => '1'] && $first['methods'] === $prefix
                && file_get_contents($directory.'/previous') === file_get_contents($directory.'/job.json'), 'failed snapshot save retains commit evidence and makes no GET');
        } elseif ($case['headUnavailable'] ?? false) {
            check($first['state'] === 'verifying' && $first['evidence'] === ['etag' => '"same"', 'version' => '1']
                && $first['methods'] === $prefix && $first['object'] === null, 'commit evidence saved before failed HEAD');
        } else {
            $received = $case['firstBytes'] ?? ($name === 'head-after-stream-timeout' ? strlen($data) : 7);
            check($first['methods'] === [...$prefix, 'GET'] && $first['reason'] === ($case['firstReason'] ?? 'short_read')
                && $first['state'] === 'verifying' && $first['object'] === null && $first['metrics']['readbackBytes'] === $received, 'initial interrupted verification');
            check($first['evidence']['version'] === $initialVersion && $first['evidence']['etag'] === '"same"'
                && $first['evidence']['bytes'] === strlen($data)
                && $first['evidence']['marker'] === file_get_contents($directory.'/remote-marker'), 'authenticated pending snapshot');
        }
        $again = $invoke('resume', $resumeOptions + ['version' => $resumeVersion]);
        $verified = $expected === 'verified';
        check($again['pid'] !== $first['pid'] && $again['attempt'] === $first['attempt'] + 1
            && $again['revision'] > $first['revision'] && $again['metrics']['submittedBytes'] === 0
            && array_sum($again['operations']) === 0, 'new process and no remote writes');
        check($again['state'] === $expected && $again['methods'] === ($verified ? ['HEAD', 'GET', 'HEAD'] : ['HEAD'])
            && $again['metrics']['readbackBytes'] === ($verified ? strlen($data) : 0)
            && ($verified ? $again['object']['version'] === $resumeVersion && $again['object']['sha256'] === hash('sha256', $data)
                : $again['object'] === null), 'resume must keep the original snapshot');
    } catch (LogicException $error) {
        fwrite(STDERR, $name.': '.$error->getMessage().PHP_EOL);
        ++$errors;
    }
}
echo json_encode(['cases' => count($cases), 'httpRequests' => $requests, 'failed' => $errors]), PHP_EOL;
exit($errors === 0 ? 0 : 1);
