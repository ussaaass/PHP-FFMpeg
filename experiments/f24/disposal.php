<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Workflow\WorkflowCheckpoint;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// Storage-only injection; never accept an existing job or mutate an application root.
$root = sys_get_temp_dir().'/f24-disposal-'.bin2hex(random_bytes(12));
if (!mkdir($root, 0700)) exit(2);
$key = random_bytes(32);
$job = new WorkflowCheckpoint($root, 'sample', $key);
$other = new WorkflowCheckpoint($root, 'sample', $key);
$plan = ['tracks' => [['low']]];
$dir = $root.'/'.hash('sha256', 'sample');
$state = $dir.'/state.json';
function reject(callable $operation): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        echo get_class($error), PHP_EOL;
        return;
    }
    throw new LogicException('Expected refusal');
}
$job->begin($plan, false);
reject(fn () => $other->abandon());
$job->finish(false);
$bytes = file_get_contents($state);
$orphan = $dir.'/write-'.bin2hex(random_bytes(12));
file_put_contents($orphan, substr($bytes, 0, 75));
reject(fn () => (new WorkflowCheckpoint($root, 'sample', random_bytes(32)))->abandon());
foreach (['{', substr($bytes, 0, -2), str_repeat('x', 16777217)] as $bad) {
    file_put_contents($state, $bad);
    reject(fn () => $other->abandon());
    if (file_get_contents($state) !== $bad) throw new LogicException('Mutated rejected data');
}
file_put_contents($state, $bytes);
$payload = json_decode(explode("\n", $bytes, 2)[1], true, 24, JSON_THROW_ON_ERROR);
foreach (['schema' => 'unknown', 'revision' => -1, 'attempt' => 129, 'job' => 'wrong', 'status' => 'unknown', 'run' => null] as $field => $value) {
    $changed = $payload;
    $changed[$field] = $value;
    $json = json_encode($changed, JSON_THROW_ON_ERROR);
    file_put_contents($state, hash_hmac('sha256', $json, $key)."\n".$json);
    reject(fn () => $other->abandon());
}
file_put_contents($state, $bytes);
$preview = $other->previewCleanup();
if ($preview['retained'] !== [basename($orphan)] || file_get_contents($state) !== $bytes) exit(3);
reject(fn () => $job->cleanup());
$other->abandon();
reject(fn () => $job->begin($plan, true));
if (!is_file($orphan) || $job->status()['disposal'] !== 'abandon') exit(4);
echo json_encode($job->abandon(), JSON_THROW_ON_ERROR), PHP_EOL;
