<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\KeyMaterial;
use FFMpeg\Format\Hls\Vod\{PlaylistRenderer, RecoveryJournal, SealedObjectSink, TranscodePlan, VodTranscoder};

require __DIR__.'/../../vendor/autoload.php';

$hevcCopy = ($argv[2] ?? '') === 'copy-hevc';
$copy = $hevcCopy || ($argv[2] ?? '') === 'copy';
$resume = ($argv[4] ?? '') === 'resume';
$recover = $resume || ($argv[4] ?? '') === 'recover';
if ($recover && (!function_exists('posix_kill') || (!$resume && $argv[3] !== 'software'))) throw new RuntimeException('Recovery needs POSIX; hardware requires --resume.');
$plan = TranscodePlan::create('release')->source('source.mp4')->segmentDuration(3.2)
    ->video('video', 'h264', 180, 600000)->video('high', 'h264', 360, 1600000, copy: $copy && !$hevcCopy)
    ->video('hevc', 'hevc', 360, 1200000, copy: $hevcCopy)->audio('zh', 1, 'zh', true, channels: $copy ? 1 : 2, copy: $copy)
    ->audio('en', 2, 'en', sampleRate: 44100, channels: $copy ? 1 : 2, copy: $copy)->groupBySegments($recover ? 1 : 2)->joinInit();
$sink = new class(16777216) extends SealedObjectSink {
    public array $objects = [];
    protected function submit(string $objectId, $stream): array
    {
        $data = stream_get_contents($stream);
        $this->objects[$objectId] = base64_encode($data);
        return ['lengthBytes' => strlen($data), 'sha256' => hash('sha256', $data)];
    }
    protected function discard(): void { $this->objects = []; }
};
$interrupt = $recover && $argv[1] !== 'independent';
$runner = new VodTranscoder(8388608, 60, $argv[1] !== 'independent', 1, 5,
    isolateHighest: !$interrupt && $argv[1] === 'lab', memoryStagingBytes: $argv[1] === 'lab' ? 1048576 : 0,
    overlapPreflight: $copy && $argv[1] === 'lab', videoBackend: $argv[3] ?? 'software');
$start = hrtime(true);
$secret = $argv[1] === 'lab' ? new KeyMaterial(random_bytes(32)) : null;
$run = static fn ($target, $journal) => $secret
    ? $runner->runExperimentalProtected($plan, $target, $secret, ['title' => '中文'], 2, journal: $journal)
    : $runner->run($plan, $target, journal: $journal);
$saved = $records = [];
$journal = null;
if ($interrupt) {
    $first = clone $sink;
    $pid = 0;
    $makeJournal = static function ($target) use (&$records, &$saved, &$pid, $first, $resume) {
        return new RecoveryJournal(hash_file('sha256', 'source.mp4'), $records, count($records),
            static function ($json) use (&$records, &$saved, &$pid, $first, $target) {
                $records[] = $json;
                if ($target !== $first) return;
                $saved = $first->objects;
                if ($pid) return;
                exec('ps -axo pid=,ppid=,comm=', $rows);
                foreach ($rows as $row) {
                    [$child, $parent, $name] = sscanf($row, '%d %d %s');
                    if ($parent === getmypid() && basename($name ?? '') === 'ffmpeg' && $child > 1 && posix_kill($child, 9)) {
                        $pid = $child;
                        return;
                    }
                }
                throw new RuntimeException('Missing live FFmpeg child.');
            }, static function ($id) use ($target, &$saved) {
                $data = base64_decode($target->objects[$id] ?? $saved[$id], true);
                return ['lengthBytes' => strlen($data), 'sha256' => hash('sha256', $data)];
            }, static fn ($id, $offset, $length) => substr(base64_decode($saved[$id], true), $offset, $length), resumeEncoding: $resume);
    };
    try {
        $run($first, $makeJournal($first));
        throw new RuntimeException('Expected encoder interruption.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'exited unsuccessfully') || !$pid || posix_kill($pid, 0) || !$saved || $first->objects) throw $error;
    }
    $journal = $makeJournal($sink);
}
$result = $run($sink, $journal);
if (array_intersect_key($saved, $sink->objects)) throw new RuntimeException('Repeated delivery.');
$usage = getrusage(1);
$stats = ['elapsedMs' => (hrtime(true) - $start) / 1e6, 'processes' => $result['encoderProcesses'],
    'peakStagingBytes' => $result['peakStagingBytes'], 'phpPeakBytes' => memory_get_peak_usage(true),
    'childMaxRssBytes' => $usage['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024),
    'childCpuMs' => 1000 * ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'])
        + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000];
$index = $result['index'];
$receipts = $result['receipts'];
$objects = $sink->objects + $saved;
$meta = $key = null;
if (isset($secret)) {
    $key = base64_encode($secret->bytes());
    $meta = $objects[$result['descriptorRef']];
    unset($objects[$result['descriptorRef']]);
}
$renderer = new PlaylistRenderer(measuredBandwidth: $copy);
$resolve = static fn ($kind, $id) => "/$kind/$id?epoch=2";
$selection = $copy ? ['high', 'zh', 'en'] : ['video', 'high', 'zh', 'en'];
$video = $renderer->render($index, $selection, $resolve);
$hevc = $renderer->render($index, ['hevc', 'zh', 'en'], $resolve);
$timing = $renderer->aacTiming($index, $selection);
echo json_encode(compact('stats', 'index', 'receipts', 'objects', 'key', 'meta', 'video', 'hevc', 'timing'), JSON_THROW_ON_ERROR);
