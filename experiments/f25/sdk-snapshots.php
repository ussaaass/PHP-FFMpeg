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
];
$errors = $requests = 0;
$data = file_get_contents(dirname(__DIR__, 2).'/composer.json');
foreach ($cases as $name => [$case, $resumeVersion, $expected]) {
    $directory = $root.'/'.$name;
    mkdir($directory, 0700);
    file_put_contents($directory.'/source', $data);
    $invoke = static function (string $mode, array $options) use ($argv, $name, $directory, &$requests): array {
        $child = new Process([PHP_BINARY, __DIR__.'/sdk-readback.php', $argv[1], $directory, $mode,
            json_encode($options, JSON_THROW_ON_ERROR)], timeout: 15);
        $child->mustRun();
        $result = json_decode($child->getOutput(), true, 12, JSON_THROW_ON_ERROR);
        echo json_encode(['case' => $name, 'mode' => $mode, 'exit' => $child->getExitCode()] + $result, JSON_THROW_ON_ERROR), PHP_EOL;
        $requests += count($result['methods']);
        return $result;
    };
    try {
        $first = $invoke('upload', $case + ($resumeVersion === null ? [] : ['gets' => ['short'], 'retries' => 0]));
        $prefix = ($case['multipart'] ?? false) ? ['HEAD', 'POST', 'GET', 'PUT', 'GET', 'POST', 'HEAD'] : ['HEAD', 'PUT', 'HEAD'];
        if ($resumeVersion === null) {
            check($first['methods'] === $prefix && $first['state'] === 'conflict' && $first['object'] === null
                && $first['metrics']['readbackBytes'] === 0, 'commit evidence must constrain first HEAD');
            continue;
        }
        check($first['methods'] === [...$prefix, 'GET'] && $first['reason'] === 'short_read' && $first['state'] === 'verifying'
            && $first['object'] === null && $first['metrics']['readbackBytes'] === 7 && $first['metrics']['submittedBytes'] === strlen($data), 'initial short read');
        $again = $invoke('resume', ['version' => $resumeVersion, 'multipart' => $case['multipart'] ?? false]);
        $verified = $expected === 'verified';
        check($again['pid'] !== $first['pid'] && $again['attempt'] === $first['attempt'] + 1
            && $again['revision'] > $first['revision'] && $again['metrics']['submittedBytes'] === 0, 'new process and no submission');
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
