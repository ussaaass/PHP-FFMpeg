<?php

declare(strict_types=1);

require_once __DIR__ . '/ump-media-index.php';

// Deterministic multipart simulator. Only the receiver owns temporary files.
final class UploadProbe
{
    public const PART = 16384;
    private array $pending = [];
    private array $files = [];
    private array $sealed = [];
    private array $uploaded = [];
    private string $buffer = '';
    private int $part = 0;
    private bool $aborted = false;
    public int $waits = 0;
    public int $retries = 0;
    public int $peak = 0;
    public int $parts = 0;
    public int $early = 0;

    public function __construct(private string $fault) {}

    public function append(string $id, $stream, int $length, HashContext $hash): void
    {
        while ($length > 0) {
            $chunk = fread($stream, min($length, self::PART - strlen($this->buffer)));
            requireIndex($chunk !== false && $chunk !== '', 'truncated');
            hash_update($hash, $chunk);
            $length -= strlen($chunk);
            $this->buffer .= $chunk;
            if (strlen($this->buffer) === self::PART) {
                $this->enqueue($id);
            }
        }
    }

    private function enqueue(string $id): void
    {
        if (count($this->pending) === 2) {
            ++$this->waits;
            $this->complete();
        }
        $this->pending[] = [$id, $this->part++, $this->buffer];
        $this->buffer = '';
        ++$this->parts;
        $this->peak = max($this->peak, count($this->pending));
    }

    private function complete(): void
    {
        // Alternate newest and oldest to exercise out-of-order completion.
        [$id, $part, $bytes] = $this->waits % 2 ? array_pop($this->pending) : array_shift($this->pending);
        $file = $this->files[$id];
        if (!isset($this->sealed[$id])) {
            ++$this->early;
        }
        requireIndex($this->fault !== 'cancel', 'cancel');
        for ($attempt = 0; ; ++$attempt) {
            requireIndex(fseek($file, $part * self::PART) === 0 && fwrite($file, $bytes) === strlen($bytes), 'write');
            // Lost acknowledgement after writing: replay the same bytes at the same position.
            if ($this->fault !== 'permanent' && ($this->fault !== 'retry' || $this->retries > 0)) {
                break;
            }
            requireIndex($attempt === 0, 'retry exhausted');
            ++$this->retries;
        }
        $this->acknowledge($id);
        if ($this->fault === 'observe' && $this->early === 1) {
            echo "part acknowledged\n";
        }
    }

    public function open(string $id): void
    {
        requireIndex(!isset($this->files[$id]) && !isset($this->uploaded[$id]), 'reuse');
        $this->files[$id] = tmpfile();
        requireIndex(is_resource($this->files[$id]), 'temporary file');
        $this->part = 0;
    }

    public function seal(string $id, int $size): void
    {
        if ($this->buffer !== '') {
            $this->enqueue($id);
        }
        $this->sealed[$id] = $size;
        $this->acknowledge($id);
    }

    private function acknowledge(string $id): void
    {
        if (!isset($this->sealed[$id]) || in_array($id, array_column($this->pending, 0), true)) {
            return;
        }
        $file = $this->files[$id];
        requireIndex(fstat($file)['size'] === $this->sealed[$id], 'size');
        rewind($file);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $file);
        $this->uploaded[$id] = hash_final($hash);
        fclose($file);
        unset($this->files[$id]);
    }

    public function finish(array $expected): array
    {
        while ($this->pending) {
            $this->complete();
        }
        if ($this->fault === 'missing receipt') {
            array_pop($this->uploaded);
        } elseif ($this->fault === 'wrong receipt') {
            $this->uploaded[array_key_first($this->uploaded)] = str_repeat('0', 64);
        }
        requireIndex(!$this->aborted && !$this->files && count($expected) === count($this->uploaded)
            && !array_diff_assoc($expected, $this->uploaded), 'receipt');
        return $this->uploaded;
    }

    public function abort(): void
    {
        foreach ($this->files as $file) {
            fclose($file);
        }
        $this->aborted = true;
        $this->files = $this->pending = $this->sealed = $this->uploaded = [];
        $this->buffer = '';
    }
}

function notification(): array
{
    $line = fgets(STDIN);
    requireIndex($line !== false, 'incomplete');
    return json_decode($line, true, 32, JSON_THROW_ON_ERROR);
}

function packageTrack(array $track, string $layout, UploadProbe $sink, array &$objects, array &$hashes): array
{
    $name = $track['trackId'];
    $limit = integer($track['limit'], 1);
    unset($track['limit']);
    $track['segments'] = [];
    $size = $count = $group = $sequence = 0;
    $end = null;
    $seal = function () use (&$size, &$count, &$group, &$objects, &$hashes, &$id, &$hash, $sink) {
        $sink->seal($id, $size);
        $objects[] = ['objectId' => $id, 'lengthBytes' => $size];
        $hashes[$id] = hash_final($hash);
        ++$group;
        $size = $count = 0;
    };
    while (true) {
        $event = notification();
        requireIndex($event['track'] === $name, 'track');
        if ($event['type'] === 'finishTrack') {
            requireIndex($sequence > 0 && $event['count'] === $sequence, 'missing');
            requireIndex($event['playlistTicks'] === array_column($track['segments'], 'playlistTicks'), 'playlist');
            if ($size) {
                $seal();
            }
            return $track;
        }
        $init = !isset($track['init']);
        requireIndex($event['type'] === ($init ? 'init' : 'media') && $event['closed'] === true, 'completion');
        if (!$init) {
            requireIndex($event['sequence'] === $sequence, 'sequence');
            $start = integer($event['startTicks']);
            requireIndex($end === null || $start === $end, 'timeline');
            $end = integer($start + integer($event['packetTicks'], 1));
        }
        requireIndex(preg_match('/^[a-z]+$/D', $name) === 1, 'track');
        $path = $init ? "$name.mp4" : "$name-$sequence.m4s";
        $length = integer($event['length'], 1);
        requireIndex($length <= 4194304, 'unit limit');
        $stream = fopen($path, 'rb');
        requireIndex($stream !== false && fstat($stream)['size'] === $length, 'truncated');
        if ($layout === 'bytes' && $size && $size + $length > $limit) {
            $seal();
        }
        if (!$size) {
            $id = "$name-$group";
            $sink->open($id);
            $hash = hash_init('sha256');
        }
        try {
            $sink->append($id, $stream, $length, $hash);
        } finally {
            fclose($stream);
        }
        $unit = ['type' => $event['type'], 'objectId' => $id, 'offsetBytes' => $size, 'lengthBytes' => $length, 'encrypted' => false];
        $size += $length;
        if ($init) {
            $track['init'] = $unit;
        } else {
            $track['segments'][] = $unit + array_intersect_key($event, array_flip(['sequence', 'startTicks', 'packetTicks', 'playlistTicks']));
            ++$sequence;
            ++$count;
        }
        if ($layout === 'separate' || ($layout === 'grouped' && $count === $limit) || ($layout === 'bytes' && $size >= $limit)) {
            $seal();
        }
    }
}

$config = notification();
$sink = new UploadProbe($config['fault']);
try {
    $facts = $config['facts'];
    $facts['objects'] = $hashes = [];
    foreach ($facts['tracks'] as $i => $track) {
        $facts['tracks'][$i] = packageTrack($track, $facts['layout'], $sink, $facts['objects'], $hashes);
    }
    $finish = notification();
    requireIndex($finish['type'] === 'finish' && $finish['exit'] === 0, 'encoder');
    $index = buildIndex($facts);
    validateIndex($index);
    $receipts = $sink->finish($hashes);
    echo json_encode(['state' => 'publishable', 'index' => $index, 'receipts' => $receipts, 'stats' => $sink], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $sink->abort();
    $sink->abort();
    echo json_encode(['state' => 'aborted', 'reason' => $error->getMessage()], JSON_THROW_ON_ERROR);
    exit(2);
}
