<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\{KeyMaterial, UnitProtector};
use FFMpeg\Format\Hls\Vod\{MediaIndex, PlaylistRenderer, RecoveryJournal, SealedObjectSink, TranscodePlan, VodTranscoder};

require __DIR__.'/../../vendor/autoload.php';

$journal = null;
$next = [];
if (isset($argv[1])) {
    $stop = (int) $argv[1];
    $records = is_file('journal') ? file('journal', FILE_IGNORE_NEW_LINES) : [];
    $seek = ($argv[3] ?? '') === 'seek';
    $resume = $seek || ($argv[3] ?? '') === 'resume';
    if ($resume) foreach ($records as $record) {
        [, , , $object, , $units] = json_decode($record, true, 8, JSON_THROW_ON_ERROR);
        $next[explode('/', $object)[1]] = end($units)[0] + 1;
    }
    $journal = new RecoveryJournal(hash_file('sha256', 'source.mp4'), $records, (int) $argv[2],
        static function ($json) use ($stop) {
            static $written = 0;
            if (file_put_contents('journal', $json."\n", FILE_APPEND) !== strlen($json) + 1) throw new RuntimeException('Journal write failed.');
            if (++$written === $stop) throw new RuntimeException('Injected checkpoint interruption.');
        }, static function ($id) {
            $file = str_replace('/', '-', $id);
            return ['lengthBytes' => filesize($file), 'sha256' => hash_file('sha256', $file)];
        }, static fn ($id, $offset, $length) => file_get_contents(str_replace('/', '-', $id), false, null, $offset, $length),
        resumeEncoding: $resume, seekVideo: $seek);
}

$plan = TranscodePlan::create('long')->source('source.mp4')->segmentDuration(3.2)
    ->video('low', 'h264', 90, 100000)->video('high', 'h264', 180, 250000)
    ->audio('zh', 1, 'zh', true, channels: 1, bitrate: 64000)
    ->audio('en', 2, 'en', sampleRate: 44100, channels: 1, bitrate: 64000)
    ->groupBySegments($journal ? 2 : 100)->joinInit();
$sink = new class(33554432) extends SealedObjectSink {
    public int $accepted = 0;
    public int $waits = 0;
    private int $lastBlocked = -1;
    public function ready(string $objectId, int $length): bool
    {
        if ($this->accepted % 101 === 1 && $this->accepted !== $this->lastBlocked && !str_ends_with($objectId, '.bin')) {
            $this->lastBlocked = $this->accepted;
            return false;
        }
        return true;
    }
    protected function submit(string $objectId, $stream): array
    {
        $file = str_replace('/', '-', $objectId);
        if (file_exists($file)) throw new RuntimeException('Duplicate object delivery.');
        $size = file_put_contents($file, $stream);
        if (!$size) throw new RuntimeException('Failed local delivery.');
        return ['lengthBytes' => $size, 'sha256' => hash_file('sha256', $file)];
    }
    protected function discard(): void {} // Node removes the private working directory.
};
$key = stream_get_contents(STDIN);
$runner = new VodTranscoder(16777216, 3600, threads: 2, maxProcesses: 2, maxEncoderThreads: 4,
    isolateHighest: true, memoryStagingBytes: 4194304, autoThreads: true, maxInputPixels: 57600);
$resources = $runner->resources($plan);
$start = hrtime(true);
$skipped = $next;
$samples = $rss = [];
$result = $runner->runExperimentalProtected($plan, $sink, new KeyMaterial($key), revision: 2,
    progress: static function ($id, $sequence) use ($sink, &$next, &$samples, &$rss) {
        if (($next[$id] ?? 0) !== $sequence) throw new RuntimeException('Out of order progress.');
        $next[$id] = $sequence + 1;
        if (++$sink->accepted % 1000 === 1) {
            $samples[] = memory_get_usage();
            $rows = [];
            exec('ps -axo ppid=,rss=,comm=', $rows, $status);
            if ($status !== 0) throw new RuntimeException('Cannot sample child RSS.');
            $sum = 0;
            foreach ($rows as $row) {
                [$parent, $size, $command] = sscanf($row, '%d %d %s');
                if ($parent === getmypid() && basename($command ?? '') === 'ffmpeg') $sum += $size;
            }
            $rss[] = $sum;
        }
    }, wait: static function () use ($sink) { ++$sink->waits; usleep(10000); }, journal: $journal);
$elapsed = (hrtime(true) - $start) / 1e9;
$json = $result['index']->toJson();
$index = MediaIndex::fromJson($json, 'long', UnitProtector::PROFILE);
$lists = (new PlaylistRenderer())->render($index, array_keys($index->tracks()), static fn ($kind, $id) => "/$kind/$id");
foreach ($index->tracks() as $id => $track) {
    if ($next[$id] !== count($track['segments'])) throw new RuntimeException('Missing progress.');
    $list = $lists['media'][$id];
    preg_match_all('/^#EXTINF:([0-9.]+),/m', $list, $durations);
    if (!str_contains($list, '#EXT-X-ENDLIST') || count($durations[1]) !== $next[$id]
        || abs(array_sum($durations[1]) * $track['timescale'] - $track['durationTicks']) > 1) {
        throw new RuntimeException('Playlist duration or count mismatch: '.$id);
    }
}
$usage = getrusage(1);
echo json_encode(['index' => $index, 'receipts' => $result['receipts'], 'stats' => [
    'childCpu' => round($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']
        + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6, 2),
    'seconds' => round($elapsed, 2), 'segments' => $next, 'skipped' => $skipped, 'waits' => $sink->waits,
    'processes' => $result['encoderProcesses'], 'peakStaging' => $result['peakStagingBytes'], 'seek' => $result['videoSeekSeconds'] ?? [],
    'phpBytes' => $samples, 'phpPeak' => memory_get_peak_usage(true), 'childKiB' => $rss, 'resources' => $resources,
]], JSON_THROW_ON_ERROR);
