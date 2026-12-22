<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\{SealedObjectSink, TranscodePlan, VodTranscoder};

require __DIR__.'/../../vendor/autoload.php';

$height = (int) $argv[1];
$mixed = in_array($argv[2], ['serial', 'overlap'], true);
$copy = $mixed || $argv[2] === 'copy';
$backend = $argv[5] ?? ($argv[2] === 'videotoolbox' ? 'videotoolbox' : 'software');
$ladder = $argv[2] === 'ladder';
$quality = in_array($argv[2], ['quality', 'scaled'], true);
$compare = $copy || $quality || in_array($argv[2], ['encode', 'software', 'videotoolbox'], true);
$durationMs = (int) round((float) ($argv[3] ?? '10.36') * 1000);
$outputHeight = $argv[2] === 'scaled' ? 720 : $height;
$bitrate = [180 => 250000, 720 => 2500000, 1080 => 5000000, 2160 => 16000000][$outputHeight];
$plan = TranscodePlan::create('bench')->source('source.mp4')->segmentDuration(3.2)
    ->video('top', $argv[4] ?? 'h264', $outputHeight, $bitrate, copy: $copy);
if ($ladder && $height === 2160) $plan->video('high', $argv[4], 1080, 5000000);
if (!$compare) $plan->video('mid', $argv[4] ?? 'h264', 720, 2500000)->video('low', $argv[4] ?? 'h264', 360, 700000);
if ($mixed) $plan->video('low', 'h264', 360, 700000);
$plan->audio('en', 1, 'en', true, channels: $compare ? 1 : 2, copy: $copy)->joinInit();
$sink = new class(67108864) extends SealedObjectSink {
    public int $first = 0;
    public int $firstVideo = 0;
    public int $written = 0;
    public int $read = 0;
    public bool $capture = false;
    public function write(string $objectId, int $offset, string $bytes): void
    {
        parent::write($objectId, $offset, $bytes);
        $this->written += strlen($bytes);
    }
    protected function submit(string $objectId, $stream): array
    {
        $ctx = hash_init('sha256');
        $size = hash_update_stream($ctx, $stream);
        if ($this->capture && str_starts_with($objectId, 'bench/top/')) {
            if (!rewind($stream) || file_put_contents('top.mp4', $stream, FILE_APPEND) !== $size) {
                throw new RuntimeException('Quality capture failed.');
            }
        }
        $this->read += $size;
        $this->first = $this->first ?: hrtime(true);
        if (!str_starts_with($objectId, 'bench/en/')) $this->firstVideo = $this->firstVideo ?: hrtime(true);
        return ['lengthBytes' => $size, 'sha256' => hash_final($ctx)];
    }
    protected function discard(): void {}
};
$sink->capture = $quality;
$start = hrtime(true);
$first = [];
$memory = $argv[2] === 'hybrid-memory' ? 33554432 : 0;
$result = (new VodTranscoder(timeoutSeconds: $durationMs > 3600000 ? 21600 : 3600,
    sharedDecode: $argv[2] !== 'independent', isolateHighest: str_starts_with($argv[2], 'hybrid'),
    memoryStagingBytes: $memory, overlapPreflight: $argv[2] === 'overlap',
    videoBackend: $backend, maxHardwareEncoders: 4))->run($plan, $sink,
    progress: static function ($id) use (&$first, $start) { $first[$id] ??= round((hrtime(true) - $start) / 1e6); });
$elapsed = (hrtime(true) - $start) / 1e6;
$usage = getrusage(1);
$receipts = $result['receipts'];
$tracks = $result['index']->tracks();
$timeline = [];
foreach ($tracks as $id => $track) {
    if ($track['durationTicks'] * 1000 !== $durationMs * $track['timescale']) throw new RuntimeException('Endpoint mismatch.');
    $timeline[$id] = [$track['timescale'], array_column($track['segments'], 'durationTicks')];
}
$inMemory = 0;
foreach ($tracks as $track) {
    foreach (array_merge([$track['init']], $track['segments']) as $unit) {
        if ($unit['lengthBytes'] <= intdiv($memory, count($tracks))) $inMemory += $unit['lengthBytes'];
    }
}
if ($sink->read !== $sink->written || $sink->read !== array_sum($result['index']->sizes()) || !$sink->firstVideo) {
    throw new RuntimeException('Unexpected object delivery.');
}
ksort($receipts);
echo json_encode(['elapsedMs' => round($elapsed), 'firstObjectMs' => round(($sink->first - $start) / 1e6),
    'speed' => round($durationMs / $elapsed, 2), 'staging' => $result['peakStagingBytes'],
    'firstVideoMs' => round(($sink->firstVideo - $start) / 1e6), 'processes' => $result['encoderProcesses'],
    'firstFragmentMs' => $first, 'phpPeakBytes' => memory_get_peak_usage(true),
    'memoryEligibleBytes' => $inMemory,
    'sinkWriteBytes' => $sink->written, 'sinkReadBytes' => $sink->read,
    'childCpuMs' => round(1000 * ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'])
        + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000),
    'inBlocks' => $usage['ru_inblock'], 'outBlocks' => $usage['ru_oublock'],
    'digest' => hash('sha256', json_encode(($compare && !$mixed) || $ladder ? $timeline : [$receipts, $tracks], JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR);
