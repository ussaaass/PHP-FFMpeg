<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Vod\{RecoveryJournal, SealedObjectSink, TranscodePlan, VodTranscoder};
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function receipt(string $bytes): array
{
    return ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
}

final class CheckpointSink extends SealedObjectSink
{
    public function __construct(public array $objects = [], public array $records = [])
    {
        parent::__construct(8388608);
    }

    protected function submit(string $objectId, $stream): array
    {
        if (isset($this->objects[$objectId])) throw new LogicException('Duplicate object');
        return receipt($this->objects[$objectId] = stream_get_contents($stream));
    }

    protected function discard(): void {}

    public function journal(string $group): RecoveryJournal
    {
        return new RecoveryJournal(hash_file('sha256', 'input.mp4'), $this->records, count($this->records),
            function ($record) { $this->records[] = $record; },
            fn ($id) => receipt($this->objects[$id]),
            fn ($id, $offset, $length) => substr($this->objects[$id], $offset, $length),
            resumeEncoding: $group === 'C' || $group === 'D', seekVideo: $group === 'D');
    }

    public function prefix(): self
    {
        $sink = new self();
        foreach ($this->records as $json) {
            $row = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            if (!preg_match('~/(v/[0-5]|low/[0-3])\.m4s$~', $row[3])) continue;
            $sink->objects[$row[3]] = $this->objects[$row[3]];
            $row[2] = count($sink->records);
            $sink->records[] = json_encode($row, JSON_THROW_ON_ERROR);
        }
        if (count($sink->records) !== 10) throw new LogicException('Unexpected checkpoint');
        return $sink;
    }

    public function save(string $name): void
    {
        foreach (['low', 'v'] as $id) {
            $bytes = '';
            for ($i = 0; $i < 9; ++$i) $bytes .= $this->objects["seek/$id/$i.m4s"];
            file_put_contents("$name-$id.mp4", $bytes);
        }
        file_put_contents("$name.json", json_encode(array_map('receipt', $this->objects), JSON_THROW_ON_ERROR));
    }
}

$iterations = (int) ($argv[2] ?? 2);
$threads = (int) ($argv[3] ?? 2);
if ($iterations < 2 || empty($argv[1]) || !mkdir($argv[1], 0700) || !chdir($argv[1])) {
    throw new InvalidArgumentException('Usage: php recovery.php NEW_DIRECTORY [iterations >= 2] [threads]');
}
if (isset($argv[4])) {
    if (!copy($argv[4], 'input.mp4')) throw new RuntimeException('Cannot reuse synthetic source.');
} else {
    (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
        '-t', '8.36', '-c:v', 'libx264', '-g', '25', 'input.mp4']))->mustRun();
}
echo PHP_VERSION, ' ', php_uname('m'), ' ', strtok((new Process(['ffmpeg', '-version']))->mustRun()->getOutput(), "\n"),
    ' source=', hash_file('sha256', 'input.mp4'), " threads=$threads\n";
$plan = TranscodePlan::create('seek')->source(realpath('input.mp4'))->frameRate(30000, 1001)
    ->segmentDuration(1)->video('v', 'h264', 180, 400000)->video('low', 'h264', 90, 150000)->joinInit();
$failures = 0;
foreach (['shared' => [true, false], 'independent' => [false, false], 'isolated' => [true, true]] as $mode => [$shared, $isolated]) {
    $runner = new VodTranscoder(sharedDecode: $shared, threads: $threads, isolateHighest: $isolated);
    $baseline = [];
    $prefix = new CheckpointSink();
    // A continuous, B full replay, C restart, D restart after input seek.
    foreach (['A', 'B', 'C', 'D'] as $group) {
        for ($i = 0; $i < ($group === 'A' ? 1 : $iterations); ++$i) {
            $sink = new CheckpointSink($prefix->objects, $prefix->records);
            $name = "$mode-$group-$i";
            try {
                $result = $runner->run($plan, $sink, journal: $sink->journal($group));
            } catch (Throwable $e) {
                file_put_contents("$name-error.json", json_encode(array_map('receipt', $sink->objects), JSON_THROW_ON_ERROR));
                if ($group !== 'B' || $e->getMessage() !== 'Replayed encoder prefix differs from checkpoint.') throw $e;
                ++$failures;
                echo "$name: ", $e->getMessage(), "\n";
                continue;
            }
            if ($group === 'A') $prefix = $sink->prefix();
            if ($group === 'D' && $result['videoSeekSeconds'] !== ['v' => $mode === 'shared' ? 3 : 5, 'low' => 3]) {
                throw new LogicException('Unexpected seek offsets');
            }
            $actual = $result['receipts'];
            if (count($actual) !== 18) throw new LogicException('Missing fragments');
            $first = !isset($baseline[$group]);
            if ($first) {
                $baseline[$group] = $actual;
                $sink->save($name);
            }
            $ref = ['A' => 'A', 'B' => 'A', 'C' => 'A', 'D' => 'C'][$group];
            foreach (array_unique([$ref, $group]) as $other) {
                if ($first && $other === $group) continue;
                $diff = [];
                foreach ($actual as $id => $value) {
                    if (($baseline[$other][$id] ?? null) !== $value) $diff[] = $id;
                }
                sort($diff);
                $expected = $group === 'C' && $other === 'A';
                if ($first || ($diff && !$expected)) echo "$name vs $other differences=", implode(',', $diff), "\n";
                if ($diff && !$expected) {
                    $sink->save($name);
                    ++$failures;
                }
            }
        }
    }
}
echo "iterations=$iterations failures=$failures\n";
exit($failures ? 1 : 0);
