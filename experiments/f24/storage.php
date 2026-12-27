<?php

declare(strict_types=1);

// This standalone process interposes only the workflow namespace. Never load it in applications.
namespace FFMpeg\Format\Hls\Workflow {
    function copy(string $from, string $to): bool
    {
        if ($GLOBALS['f24StorageFault'] === 'copy-denied') return false;
        $copied = \copy($from, $to);
        if ($GLOBALS['f24StorageFault'] === 'copy-exit' && $copied) exit(81);
        return $copied;
    }

    function fwrite($stream, string $bytes): int|false
    {
        if ($GLOBALS['f24StorageFault'] === 'state-exit') {
            \fwrite($stream, substr($bytes, 0, 70));
            exit(82);
        }
        return \fwrite($stream, $GLOBALS['f24StorageFault'] === 'short-write' ? substr($bytes, 0, 70) : $bytes);
    }

    function rename(string $from, string $to): bool
    {
        return $GLOBALS['f24StorageFault'] !== 'rename-denied' && \rename($from, $to);
    }

    function unlink(string $path): bool
    {
        if ($GLOBALS['f24StorageFault'] === 'unlink-denied') return false;
        $ok = \unlink($path);
        if ($GLOBALS['f24StorageFault'] === 'unlink-exit' && $ok) {
            $socket = $GLOBALS['f24DisposalSocket'];
            \fwrite($socket, 'r');
            \fread($socket, 1);
            exit(83);
        }
        return $ok;
    }
}

namespace {
    use FFMpeg\Format\Hls\Workflow\WorkflowCheckpoint;

    require dirname(__DIR__, 2).'/vendor/autoload.php';
    if (!function_exists('pcntl_fork')) throw new RuntimeException('Requires CLI PCNTL.');
    $GLOBALS['f24StorageFault'] = null;
    $root = sys_get_temp_dir().'/f24-storage-'.bin2hex(random_bytes(12));
    mkdir($root, 0700);
    $fixture = $root.'/source/vlow';
    mkdir($fixture, 0700, true);
    file_put_contents($fixture.'/index.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init_low.mp4\"\n#EXTINF:2.0,\nsegment_00000.m4s\n#EXT-X-ENDLIST\n");
    file_put_contents($fixture.'/init_low.mp4', 'fixture init');
    file_put_contents($fixture.'/segment_00000.m4s', 'fixture fragment');
    $jobId = 'storage';
    $key = random_bytes(32);
    $plan = ['tracks' => [['low']]];
    $job = new WorkflowCheckpoint($root, $jobId, $key);
    $directory = $root.'/'.hash('sha256', $jobId);
    $job->begin($plan, false);
    $job->finish(false);

    function check(bool $value): void
    {
        if (!$value) throw new RuntimeException('Unexpected fixture outcome.');
    }

    foreach (['copy-denied' => 80, 'copy-exit' => 81, 'short-write' => 80, 'state-exit' => 82, 'rename-denied' => 80] as $fault => $expected) {
        $pid = pcntl_fork();
        check($pid !== -1);
        if ($pid === 0) {
            $worker = new WorkflowCheckpoint($root, $jobId, $key);
            $worker->begin($plan, true);
            file_put_contents($root.'/prior', file_get_contents($directory.'/state.json'));
            $GLOBALS['f24StorageFault'] = $fault;
            try {
                $worker->accept('low', dirname($fixture, 1), 'fixture', [], false);
            } catch (RuntimeException $error) {
                exit(80);
            }
            exit(90);
        }
        check(pcntl_waitpid($pid, $status) === $pid && pcntl_wexitstatus($status) === $expected);
        check(file_get_contents($root.'/prior') === file_get_contents($directory.'/state.json'));
        check($job->status()['tracks'] === []);
        printf("%s %d previous snapshot retained\n", $fault, $expected);
    }
    $job->begin($plan, true);
    $job->accept('low', dirname($fixture), 'fixture', [], false);
    $job->finish(false);
    $before = $job->previewCleanup();
    check(count($before['files']) === 3 && count($before['retained']) >= 5);
    [$parentSocket, $childSocket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    stream_set_timeout($parentSocket, 5);
    stream_set_timeout($childSocket, 5);
    $pid = pcntl_fork();
    check($pid !== -1);
    if ($pid === 0) {
        fclose($parentSocket);
        $GLOBALS['f24DisposalSocket'] = $childSocket;
        $GLOBALS['f24StorageFault'] = 'unlink-exit';
        (new WorkflowCheckpoint($root, $jobId, $key))->abandon();
        exit(90);
    }
    fclose($childSocket);
    try {
        check(fread($parentSocket, 1) === 'r');
        try {
            $job->abandon();
        } catch (RuntimeException $error) {
            $contenderRejected = true;
        }
        check($contenderRejected ?? false);
        check($job->status()['disposal'] === 'abandon');
    } finally {
        fwrite($parentSocket, 'x');
        fclose($parentSocket);
    }
    check(pcntl_waitpid($pid, $status) === $pid && pcntl_wexitstatus($status) === 83);
    check($job->status()['disposal'] === 'abandon');
    $left = $job->previewCleanup();
    check(count($left['files']) === 2 && $left['retained'] === $before['retained']);
    $GLOBALS['f24StorageFault'] = 'unlink-denied';
    check(count($job->abandon()['failed']) === 2);
    $GLOBALS['f24StorageFault'] = null;
    check(count($job->abandon()['deleted']) === 2 && $job->abandon()['deleted'] === []);
    check(file_get_contents($fixture.'/segment_00000.m4s') === 'fixture fragment');
    echo "concurrent cleanup refused; exit 83, then two reported failures, then two removals; unknown entries preserved\n";
}
