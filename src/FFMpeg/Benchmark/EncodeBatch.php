<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

use FFMpeg\Format\Hls\Vod\VideoToolbox;
use Symfony\Component\Process\Process;

/** @internal Direct children only. No shell, retries or implicit encoder selection. */
final class EncodeBatch
{
    public function __construct(private BenchmarkHost $host, private array $plan) {}

    public static function settings(array $p, string $encoder, int $rate, int $limit): array
    {
        $hardware = BenchmarkPlan::hardware($encoder);
        $codec = BenchmarkPlan::CODECS[$encoder];
        $threads = $hardware ? 1 : $p['threads'];
        $gop = $p['fps'] * 2;
        $preset = $p['presets'][$encoder] ?? null;
        if ($hardware) {
            $flags = (new VideoToolbox($encoder, '', $gop, $rate, intdiv(90000, $p['fps']), $p['fps'] * $p['seconds']))->arguments();
        } else {
            $flags = ['-c:v', $encoder, '-b:v', (string) $rate, '-g', (string) $gop, '-bf', '0', '-preset', $preset];
            if ($encoder === 'libx265') {
                array_push($flags, '-x265-params', 'pools=none:frame-threads='.$threads.':wpp=0:log-level=error');
            }
        }
        $args = ['ffmpeg', '-hide_banner', '-nostdin', '-nostats', '-benchmark', '-n', '-filter_threads', '1',
            '-threads', '1', '-i', 'ref.mp4', '-map', '0:v:0', '-an', ...$flags, '-threads', (string) $threads,
            ...BenchmarkHost::colors(), '-fs', (string) $limit, 'output.mp4'];
        $backend = $hardware ? 'videotoolbox' : 'software';
        return compact('encoder', 'codec', 'backend', 'preset', 'threads', 'rate', 'args');
    }

    /** Poll direct children together. lastLive gives a conservative overlap witness. */
    public function execute(array $settings, array $ids, int $queued): array
    {
        $live = $tasks = $samples = [];
        $nextSample = 0;
        try {
            foreach ($ids as $id) {
                if ($this->host->stopReason()) break;
                $args = $settings['args'];
                $args[array_search('ref.mp4', $args, true)] = $this->host->path('ref');
                $args[array_key_last($args)] = $this->host->path($id);
                $proc = new Process($args, null, ['LC_ALL' => 'C'], null, null);
                $start = $this->host->now();
                $tasks[$id] = ['start' => $start, 'queueNs' => $start - $queued, 'lastLive' => $start];
                try {
                    $proc->start();
                    $live[$id] = $proc;
                } catch (\Throwable $e) {
                    $tasks[$id] += ['end' => $this->host->now(), 'error' => 'launch'];
                }
            }
            while ($live) {
                $reason = $this->host->stopReason();
                $pids = [];
                foreach ($live as $id => $proc) {
                    $now = $this->host->now();
                    $elapsed = $now - $tasks[$id]['start'];
                    $error = $reason;
                    if ($elapsed >= $this->plan['timeout'] * 1000000000) $error ??= 'timeout';
                    if ($this->host->bytes() > $this->plan['diskMiB'] * 1048576) $error ??= 'disk_limit';
                    if ($error !== null) $proc->stop(0.1);
                    if ($proc->isRunning()) {
                        $tasks[$id]['lastLive'] = $now;
                        $pid = $proc->getPid();
                        if ($pid !== null) $pids[$id] = $pid;
                        continue;
                    }
                    $end = $this->host->now();
                    $log = $proc->getErrorOutput();
                    $exit = $proc->getExitCode();
                    if ($exit !== 0) $error ??= 'encode';
                    $tasks[$id] += compact('end', 'exit', 'error') + ['usage' => ResourceSampler::usage($log, $end - $tasks[$id]['start'], null)];
                    unset($live[$id]);
                }
                if ($pids && $this->host->now() >= $nextSample) {
                    $at = $this->host->now();
                    $values = ResourceSampler::snapshot($pids);
                    $rss = [];
                    foreach ($pids as $id => $pid) {
                        if (isset($values[$pid]) && $live[$id]->isRunning()) {
                            $rss[$id] = $values[$pid];
                            $tasks[$id]['lastLive'] = $this->host->now();
                        }
                    }
                    if ($rss) $samples[] = compact('at', 'rss');
                    $nextSample = $at + 100000000;
                }
                if ($live) usleep(3000);
            }
        } finally {
            foreach ($live as $proc) $proc->stop(0.1);
        }
        foreach ($tasks as $id => &$task) {
            if (!isset($task['usage'])) continue;
            $values = array_column(array_column($samples, 'rss'), $id);
            $task['usage']['sampledRssBytes'] = $values ? max($values) : null;
        }
        unset($task);
        return compact('tasks', 'samples');
    }
}
