<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\{RecoveryJournal, SealedObjectSink, TranscodePlan, VodTranscoder};
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

final class LongRecoverySink extends SealedObjectSink
{
    public array $objects = [];

    protected function submit(string $id, $stream): array
    {
        if (isset($this->objects[$id])) throw new LogicException('Duplicate delivery.');
        $this->objects[$id] = stream_get_contents($stream);
        return $this->receipt($id);
    }

    public function receipt(string $id): array
    {
        return ['lengthBytes' => strlen($this->objects[$id]), 'sha256' => hash('sha256', $this->objects[$id])];
    }

    protected function discard(): void {}
}

final class CheckpointStop extends RuntimeException {}

$source = $argv[1] ?? throw new InvalidArgumentException('Provide a new temporary MP4 path.');
(new Process(['ffmpeg', '-v', 'error', '-n', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
    '-t', '120.36', '-c:v', 'libx264', '-threads', '2', '-g', '25', $source]))->mustRun();
$plan = TranscodePlan::create('long')->source($source)->frameRate(30000, 1001)->segmentDuration(1)
    ->video('v', 'h264', 180, 400000)->video('low', 'h264', 90, 150000)->joinInit();
foreach ([2, 4, 8] as $threads) {
    $runner = new VodTranscoder(sharedDecode: false, threads: $threads);
    $objects = $records = [];
    foreach ([75, 155, 0, 0] as $i => $stop) {
        $sink = new LongRecoverySink(8388608);
        $sink->objects = $objects;
        // Both final attempts start from the same second checkpoint.
        $attempt = $records;
        $journal = new RecoveryJournal(hash_file('sha256', $source), $records, count($records),
            static function ($row) use (&$attempt, $stop) {
                $attempt[] = $row;
                if (count($attempt) === $stop) throw new CheckpointStop();
            }, [$sink, 'receipt'], static fn ($id, $offset, $length) => substr($sink->objects[$id], $offset, $length),
            resumeEncoding: $i > 0, seekVideo: $i === 1 || $i === 3);
        try {
            $result = $runner->run($plan, $sink, journal: $journal);
        } catch (CheckpointStop $e) {
            $objects = $sink->objects;
            $records = $attempt;
            continue;
        }
        $receipts = $result['receipts'];
        ksort($receipts);
        if ($stop || count($receipts) !== 242 || count($attempt) !== 242 || ($i === 3 && $receipts !== $control)) {
            throw new RuntimeException("Recovery mismatch at $threads threads.");
        }
        $control = $receipts;
    }
    echo "$threads threads: 242 matching receipts\n";
}
