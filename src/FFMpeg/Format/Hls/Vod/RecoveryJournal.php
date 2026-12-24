<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** Trusted, append-only checkpoint records for one unpublished, immutable release attempt. */
final class RecoveryJournal
{
    private ?string $binding = null;
    private bool $legacyEncoding = false;
    private int $position = 0;
    private \Closure $append;
    private \Closure $receipt;
    private \Closure $read;

    /**
     * @param string $sourceSha256 Trusted digest of the immutable source (or ordered source manifest).
     * @param iterable<string> $records Complete ordered records from trusted storage, empty for a new attempt.
     * @param int $expectedRecords Independently committed count, zero for a new attempt.
     * @param callable(string):void $append Atomically persist one record or throw.
     * @param callable(string):array $receipt Confirm current immutable object lengthBytes and sha256 or throw.
     * @param callable(string,int,int):string $read Read an exact stored range by object ID, offset and length.
     * @param bool $resumeEncoding Trim encoded outputs at restored boundaries; copied streams still replay.
     * @param bool $seekVideo Allow input seeking for video-only encoders on trusted, accurately seekable sources.
     */
    public function __construct(private string $sourceSha256, private iterable $records, private int $expectedRecords, callable $append,
        callable $receipt, callable $read, private int $maxRecordBytes = 16777216, private bool $resumeEncoding = false,
        private bool $seekVideo = false)
    {
        if ($seekVideo && !$resumeEncoding) throw new \InvalidArgumentException('Video seek requires encoding restart.');
        if (!preg_match('/^[a-f0-9]{64}$/D', $sourceSha256) || $maxRecordBytes < 1 || $expectedRecords < 0) {
            throw new \InvalidArgumentException('Invalid recovery source or record budget.');
        }
        $this->append = \Closure::fromCallable($append);
        $this->receipt = \Closure::fromCallable($receipt);
        $this->read = \Closure::fromCallable($read);
    }

    public function resumeEncoding(): bool { return $this->resumeEncoding; }
    public function seekVideo(): bool { return $this->seekVideo; }

    /** @internal */
    public function verifySource(string $path, callable $cancelled): void
    {
        $stream = fopen($path, 'rb');
        if (!$stream) throw new \RuntimeException('Cannot open recovery source.');
        $hash = hash_init('sha256');
        try {
            while (!feof($stream)) {
                if ($cancelled()) throw new \RuntimeException('Recovery cancelled.');
                if (!hash_update_stream($hash, $stream, 1048576) && !feof($stream)) {
                    throw new \RuntimeException('Cannot hash recovery source.');
                }
            }
        } finally {
            fclose($stream);
        }
        if (hash_final($hash) !== $this->sourceSha256) throw new \UnexpectedValueException('Recovery source mismatch.');
    }

    /** @internal */
    public function usesLegacyEncoding(): bool { return $this->legacyEncoding; }

    /** @internal */
    public function open(ReleasePlan $plan, array $settings, ?array $legacySettings = null): \Generator
    {
        if ($this->binding !== null) throw new \LogicException('Recovery journal already opened.');
        $bind = fn (array $values) => hash('sha256', json_encode([$this->sourceSha256, $plan->versionId(), $plan->tracks(),
            $plan->layout(), $plan->joinInit(), $plan->limit(), $values], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $this->binding = $bind($settings);
        foreach ($this->records as $json) {
            if ($this->position >= $this->expectedRecords) throw new \UnexpectedValueException('Extra checkpoint record.');
            if (!is_string($json) || strlen($json) > $this->maxRecordBytes) throw new \LengthException('Invalid checkpoint size.');
            $row = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            // Only the first committed record can select the pre-upgrade encoder settings.
            if (!$this->position && $legacySettings !== null && ($row[1] ?? null) !== $this->binding
                && ($row[1] ?? null) === $bind($legacySettings)) {
                $this->binding = $row[1];
                $this->legacyEncoding = true;
            }
            if (!is_array($row) || array_keys($row) !== [0, 1, 2, 3, 4, 5] || $row[0] !== 1
                || $row[1] !== $this->binding || $row[2] !== $this->position++ || !is_string($row[3])
                || !is_array($row[4]) || !is_array($row[5]) || !$row[5]) {
                throw new \UnexpectedValueException('Invalid recovery binding or record order.');
            }
            yield [$row[3], $row[4], $row[5]];
        }
        if ($this->position !== $this->expectedRecords) throw new \UnexpectedValueException('Incomplete checkpoint journal.');
        $this->records = [];
    }

    /** @internal */
    public function confirm(string $object, array $expected): void
    {
        $actual = ($this->receipt)($object);
        if (!is_int($expected['lengthBytes'] ?? null) || $expected['lengthBytes'] < 1
            || !is_string($expected['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $expected['sha256'])
            || ($actual['lengthBytes'] ?? null) !== $expected['lengthBytes'] || ($actual['sha256'] ?? null) !== $expected['sha256']) {
            throw new \UnexpectedValueException('Checkpoint receipt mismatch.');
        }
    }

    /** @internal */
    public function read(string $object, int $offset, int $length): string
    {
        $bytes = ($this->read)($object, $offset, $length);
        if (!is_string($bytes) || strlen($bytes) !== $length) throw new \UnexpectedValueException('Short checkpoint read.');
        return $bytes;
    }

    /** @internal */
    public function record(string $object, array $expected, array $units): void
    {
        $this->confirm($object, $expected);
        $json = json_encode([1, $this->binding, $this->position, $object, $expected, $units], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > $this->maxRecordBytes) throw new \LengthException('Checkpoint size exceeded.');
        ($this->append)($json);
        ++$this->position;
    }
}
