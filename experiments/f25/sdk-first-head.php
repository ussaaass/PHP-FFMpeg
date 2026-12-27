<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

// Run through sdk-readback.php with its SDK handler, on a new private directory.
// Each case specifies [HEAD condition, next observation, optional case settings].
$cases = [
    'H01' => ['wall', '01'], 'H02' => ['paused', '01'], 'H03' => ['cancelled', '01'],
    'H04' => ['wall', '2'], 'H05' => ['wall', '1'],
    'H06' => ['paused', 'null', ['version' => null]], 'H07' => ['paused', null, ['version' => 'null']],
    'H08' => ['cancelled', '01', ['commitVersion' => '1']],
    'H09' => ['marker', false], 'H10' => ['length', false],
    'H11' => ['paused', 'missing', ['commit503' => true]],
    'H12' => ['cancelled', 'missing', ['commit503' => true]],
    'H13' => ['wall', 'missing', ['commit503' => true]],
    'H14' => ['paused', '01', ['commit503' => true]], 'H15' => ['paused', '1', ['commit503' => true]],
    'H16' => ['paused', 'missing', ['commitExit' => true]],
    'H17' => ['paused', '01', ['multipart' => true]], 'H18' => ['cancelled', '01', ['multipart' => true]],
    'H19' => ['overall', '01', ['multipart' => true]],
    'H20' => ['paused', 'missing', ['multipart' => true, 'commitLost' => true]],
    'H21' => ['paused', '1', ['multipart' => true]],
    'H22' => ['cancelled', '01', ['multipart' => true, 'commitVersion' => '1']],
    'H23' => ['paused', false, ['snapshotSaveFails' => true]], 'H24' => ['observer', '01'],
    'H25' => ['verify', '01'], 'H26' => ['request', '01'], 'H27' => ['object', '01'],
    'H28' => ['verify-503', '1'], 'H29' => ['wall', '1', ['stopHead' => 2]],
    'H30' => ['cancelled', '01', ['stopHead' => 2, 'last' => '01']],
    'H31' => ['paused', '01', ['twice' => true]],
    'H32' => ['paused', false, ['verified' => true]],
    'H33' => ['signal-time', '01'],
];
$key = bin2hex(random_bytes(32));
$requests = $calls = $failures = 0;
$small = file_get_contents(dirname(__DIR__, 2).'/composer.json');
foreach ($cases as $id => $scenario) {
    [$stop, $next] = $scenario;
    $case = ($scenario[2] ?? []) + ['stopHead' => 1, 'version' => '1', 'key' => 'media/file', 'etag' => '"fixture"'];
    $dir = $root.'/'.$id;
    mkdir($dir, 0700);
    $multipart = $case['multipart'] ?? false;
    if ($multipart) $case['partBytes'] = 5242880;
    $data = $multipart ? str_pad($small, 10485777, $small) : $small;
    $bytes = strlen($data);
    $sha = hash('sha256', $data);
    file_put_contents($dir.'/source', $data);
    $base = array_intersect_key($case, array_flip(['key', 'etag', 'multipart', 'partBytes', 'version']));
    $prefix = $multipart ? ['HEAD', 'POST', 'GET', 'PUT', 'PUT', 'PUT', 'GET', 'POST'] : ['HEAD', 'PUT'];
    $pids = [];
    $invoke = static function (string $mode, array $options) use ($argv, $dir, $key, $id, &$requests, &$calls, &$pids): array {
        $child = new Process([PHP_BINARY, __DIR__.'/sdk-readback.php', $argv[1], $dir, $mode,
            json_encode($options + ['stopHead' => 0], JSON_THROW_ON_ERROR), 'status-exit'], env: ['F25_HEAD_FIXTURE_KEY' => $key], timeout: 20);
        $child->run();
        if ($options['commitExit'] ?? false) {
            check($child->getExitCode() === 72, 'worker must exit during commit');
            $status = (new FFMpeg\Storage\UploadCheckpoint($dir, 'job', $key))->status();
            $result = json_decode(file_get_contents($dir.'/exit-trace'), true, 12, JSON_THROW_ON_ERROR) + [
                'state' => $status->state(), 'object' => $status->verifiedObject(),
                'evidence' => json_decode(substr(file_get_contents($dir.'/job.json'), 65), true, 12, JSON_THROW_ON_ERROR)['evidence'],
                'remoteSha256' => hash_file('sha256', $dir.'/remote-object')];
        } else {
            $result = json_decode($child->getOutput(), true, 12, JSON_THROW_ON_ERROR);
            check($child->getExitCode() === ($result['reason'] !== null ? 10 : ($result['state'] === 'verified' ? 0 : 11)), 'worker exit status');
        }
        check(!in_array($result['pid'], $pids, true), 'independent worker process');
        $pids[] = $result['pid'];
        ++$calls;
        $requests += count($result['methods']);
        echo json_encode(['case' => $id, 'call' => count($pids), 'mode' => $mode,
            'exit' => $child->getExitCode()] + $result, JSON_THROW_ON_ERROR), PHP_EOL;
        return $result;
    };
    $noCompletion = static function (array $result): bool {
        return !$result['returnedReceipt'] && !in_array(100, array_column($result['progress'], 1), true);
    };
    try {
        $preflight = !empty($case['commit503']) || !empty($case['commitExit']) || !empty($case['commitLost']);
        $historical = $case['verified'] ?? false;
        $observedTrace = [...$prefix, 'HEAD'];
        if ($preflight || $historical) {
            $start = $invoke('upload', $case + ['stop' => null]);
            $expected = $historical ? 'verified' : (!empty($case['commitExit']) ? 'completing' : 'completion_unknown');
            check($start['state'] === $expected && $start['remoteSha256'] === $sha
                && $start['methods'] === ($historical ? [...$prefix, 'HEAD', 'GET', 'HEAD'] : $prefix)
                && ($historical || ($start['evidence'] ?? null) === null), 'initial commit and persisted state');
            $first = $invoke('resume', $base + ['stop' => $stop, 'stopHead' => 1]);
            $observedTrace = ['HEAD'];
        } else {
            $first = $invoke('upload', $case + ['stop' => $stop]);
            if ($case['stopHead'] === 2) $observedTrace = [...$observedTrace, 'GET', 'HEAD'];
        }

        // Record the next invocation even if the original implementation lost evidence.
        $second = null;
        if (!empty($case['twice'])) $second = $invoke('resume', $base + ['stop' => 'cancelled', 'stopHead' => 1]);
        $resumed = null;
        if ($next !== false) {
            if ($next === 'missing') {
                rename($dir.'/remote-object', $dir.'/remote-object-retained');
                rename($dir.'/remote-marker', $dir.'/remote-marker-retained');
            }
            $resumed = $invoke('resume', ['version' => $next === 'missing' ? $case['version'] : $next] + $base);
        }

        $reason = match ($stop) {
            'paused', 'cancelled' => $case['snapshotSaveFails'] ?? false ? 'checkpoint_io' : $stop,
            'marker', 'length' => null,
            'observer' => 'observer_failed',
            default => 'deadline',
        };
        $untrusted = in_array($stop, ['marker', 'length'], true);
        $notSaved = in_array($id, ['H23', 'H28'], true);
        $markerFile = $dir.'/remote-marker'.($next === 'missing' ? '-retained' : '');
        $snapshot = ['bytes' => $bytes, 'etag' => $case['etag'], 'version' => $case['version'], 'marker' => file_get_contents($markerFile)];
        if ($resumed !== null) {
            $state = $next === 'missing' ? 'verifying' : ($next === $case['version'] ? 'verified' : 'conflict');
            $success = $state === 'verified';
            check($resumed['state'] === $state && $resumed['methods'] === ($success ? ['HEAD', 'GET', 'HEAD'] : ['HEAD'])
                && $resumed['metrics']['submittedBytes'] === 0 && $resumed['metrics']['readbackBytes'] === ($success ? $bytes : 0)
                && array_sum($resumed['operations']) === 0 && $resumed['returnedReceipt'] === $success
                && in_array(100, array_column($resumed['progress'], 1), true) === $success
                && ($success ? $resumed['object']['sha256'] === $sha && $resumed['object']['version'] === $next : $resumed['object'] === null)
                && ($next === 'missing' ? $resumed['remoteSha256'] === null && $resumed['retainedSha256'] === $sha
                    && $resumed['evidence'] === $snapshot : $resumed['remoteSha256'] === $sha), 'resume must preserve identity and never write');
        }
        check($first['methods'] === $observedTrace && $first['reason'] === $reason && $noCompletion($first)
            && $first['remoteSha256'] === $sha && $first['metrics']['readbackBytes'] === ($case['stopHead'] === 2 ? $bytes : 0), 'interrupted HEAD boundary');
        $expectedEvidence = $notSaved ? ['etag' => $case['etag'], 'version' => null] : $snapshot;
        check($first['state'] === ($untrusted ? 'conflict' : ($historical ? 'verified' : 'verifying'))
            && $first['evidence'] === ($untrusted || $historical ? null : $expectedEvidence)
            && $first['object'] === ($historical ? $start['object'] : null), 'checkpoint records only trusted observations');
        if ($second !== null) {
            check($second['reason'] === 'cancelled' && $second['methods'] === ['HEAD'] && $noCompletion($second)
                && $second['evidence'] === $snapshot && $second['object'] === null, 'second interruption must preserve first snapshot');
        }
        if ($notSaved && $id === 'H23') {
            check(file_get_contents($dir.'/previous') === file_get_contents($dir.'/job.json'), 'failed save must leave previous checkpoint intact');
        }
    } catch (Throwable $error) {
        ++$failures;
        fwrite(STDERR, $id.': '.$error->getMessage().PHP_EOL);
    }
}
echo json_encode(['cases' => count($cases), 'calls' => $calls, 'httpRequests' => $requests, 'failed' => $failures]), PHP_EOL;
exit($failures === 0 ? 0 : 1);
