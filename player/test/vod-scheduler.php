<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\{SealedObjectSink, TranscodeBudget, TranscodePlan, TranscodeScheduler, VodTranscoder};
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$worker = ($argv[1] ?? '') === '--worker';
$dir = $worker ? getcwd() : sys_get_temp_dir().'/vod-scheduler-'.bin2hex(random_bytes(12));
$source = $dir.'/source.mp4';
$runner = new VodTranscoder(timeoutSeconds: 60);
$plan = TranscodePlan::create('bench')->source($source)->segmentDuration(3.2)
    ->video('top', 'h264', 360, 900000)->video('low', 'h264', 180, 400000)->audio('en', 1, 'en')->joinInit();

if ($worker) {
    $mode = $argv[2];
    $sink = new class(8388608) extends SealedObjectSink {
        public int $aborts = 0;
        protected function submit(string $objectId, $stream): array
        {
            $ctx = hash_init('sha256');
            return ['lengthBytes' => hash_update_stream($ctx, $stream), 'sha256' => hash_final($ctx)];
        }
        protected function discard(): void { ++$this->aborts; }
    };
    try {
        $result = $runner->run($plan, $sink, cancelled: static fn () => $mode === 'cancel' && is_file('cancel'),
            progress: static function () use ($mode) {
                if ($mode === 'fail') throw new RuntimeException('Injected failure.');
                if ($mode !== 'cancel') return;
                echo "ready\n";
                flush();
                $until = hrtime(true) + 5000000000;
                while (!is_file('cancel') && hrtime(true) < $until) usleep(10000);
                check(is_file('cancel'), 'Cancellation signal missing.');
            });
        check($mode === 'ok' && count($result['index']->tracks()) === 3, 'Unexpected success.');
        foreach ($result['index']->tracks() as $track) {
            check($track['durationTicks'] * 100 === 756 * $track['timescale'], 'Endpoint mismatch.');
        }
        echo 'ok';
    } catch (RuntimeException $error) {
        if ($mode === 'fail' && $error->getMessage() === 'Injected failure.') $code = 41;
        elseif ($mode === 'cancel' && str_contains($error->getMessage(), 'cancelled')) $code = 42;
        else throw $error;
        check($sink->aborts === 1 && !$sink->receipts(), 'Incomplete abort.');
        exit($code);
    }
    exit(0);
}

$count = in_array('--extended', $argv, true) ? 200 : 24;
$queue = new TranscodeScheduler(new TranscodeBudget(2, 2, 12, 0, 0, 1073741824, 134217728));
$idle = $queue->status();
$active = [];
$peak = $completed = $errors = $cancelled = 0;
check(mkdir($dir, 0700), 'Temporary directory unavailable.');
try {
    (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=640x360:rate=25',
        '-f', 'lavfi', '-i', 'sine=sample_rate=48000', '-t', '7.56', '-c:v', 'libx264', '-preset', 'ultrafast',
        '-c:a', 'aac', $source]))->mustRun();
    $preview = $runner->resources($plan);
    foreach (['cancel', 'fail', 'queued'] as $id) $queue->enqueue($id, $preview, 536870912, 1, 10);
    for ($i = 0; $i < $count; ++$i) $queue->enqueue("job$i", $preview, 536870912, 1, $i % 3);
    check($queue->cancelQueued('queued'), 'Queued cancellation failed.');
    $start = hrtime(true);
    $overload = false;
    $recovered = false;
    do {
        while ($execution = $queue->next()) {
            $id = $execution->id();
            $mode = str_starts_with($id, 'job') ? 'ok' : $id;
            if ($mode === 'ok') {
                check($errors === 1 && $cancelled === 1, 'Dispatched while overloaded.');
                if (!$completed) check(!$active && $queue->status()['limit'] === 1, 'Skipped reduced concurrency.');
                if ($active) $recovered = true;
            }
            $process = new Process([PHP_BINARY, __FILE__, '--worker', $mode], $dir);
            $process->setTimeout(null);
            try {
                $process->start();
            } catch (Throwable $error) {
                $queue->finish($execution);
                throw $error;
            }
            $active[$id] = [$execution, $process];
            $peak = max($peak, count($active));
        }
        if (!$overload && $peak === 2) {
            $queue->feedback(0.95, 0.4);
            check($queue->status()['paused'] && $queue->status()['running'] === 2, 'Failed to pause admission.');
            $overload = true;
        }
        foreach ($active as $id => [$execution, $process]) {
            if ($process->isRunning()) {
                if ($id === 'cancel' && !$execution->cancelled() && str_contains($process->getOutput(), 'ready')) {
                    $execution->cancel();
                    check(touch($dir.'/cancel'), 'Cannot signal worker.');
                }
                continue;
            }
            $queue->finish($execution);
            unset($active[$id]);
            $expected = match ($id) { 'cancel' => 42, 'fail' => 41, default => 0 };
            check($process->getExitCode() === $expected, "$id failed: ".$process->getErrorOutput());
            if ($id === 'cancel') ++$cancelled;
            elseif ($id === 'fail') ++$errors;
            else {
                check($process->getOutput() === 'ok', 'Missing delivery confirmation.');
                ++$completed;
            }
        }
        if (!$active || $completed > 0) $queue->feedback(0.4, 0.4);
        check(hrtime(true) - $start < $count * 15000000000, 'Scheduler deadline exceeded.');
        usleep(20000);
    } while ($active || $queue->status()['queued']);
    check($queue->status() === $idle && $recovered && $peak === 2 && $completed === $count && $errors === 1 && $cancelled === 1,
        'Unexpected final scheduler state.');
    $elapsedMs = round((hrtime(true) - $start) / 1e6);
    echo json_encode(compact('completed', 'errors', 'cancelled', 'peak', 'elapsedMs'), JSON_THROW_ON_ERROR)."\n";
} finally {
    foreach ($active as [$execution, $process]) {
        $process->wait();
        $queue->finish($execution);
    }
    foreach ([$source, $dir.'/cancel'] as $file) if (is_file($file)) unlink($file);
    rmdir($dir);
}
