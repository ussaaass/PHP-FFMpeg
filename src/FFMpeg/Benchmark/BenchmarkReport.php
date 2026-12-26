<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

/** The replay reader never invokes a media tool or opens any path in a report. */
final class BenchmarkReport implements \IteratorAggregate, \JsonSerializable
{
    private const MAX_BYTES = 33554432;
    private const MAX_LINE = 1048576;
    private int $bytes = 0;
    private array $rows = [];

    /** @internal */
    public function append(array $row): void
    {
        $size = strlen(self::line($row));
        if ($size > self::MAX_LINE || $this->bytes + $size > self::MAX_BYTES) throw new \LengthException('Report limit exceeded.');
        $this->bytes += $size;
        $this->rows[] = $row;
    }

    public static function line(array $row): string
    {
        return json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES, 32)."\n";
    }

    public function getIterator(): \Traversable { yield from $this->rows; }
    public function jsonSerialize(): array { return $this->rows; }
    public function summary(): array { return $this->rows[array_key_last($this->rows)]; }
    public function exitCode(): int { return $this->summary()['exitCode']; }

    public function writeTo($stream): void
    {
        foreach ($this->rows as $row) {
            $line = self::line($row);
            if (fwrite($stream, $line) !== strlen($line)) throw new \RuntimeException('Incomplete report write.');
        }
    }

    public static function verify(string $path): self
    {
        if (str_contains($path, '://') || str_contains($path, "\0") || !stream_is_local($path) || !is_file($path) || filesize($path) > self::MAX_BYTES) throw new \UnexpectedValueException('Invalid input.');
        $stream = fopen($path, 'rb');
        if (!$stream) throw new \UnexpectedValueException('Unreadable report.');
        set_error_handler(static function () { throw new \UnexpectedValueException('Missing report field.'); }, E_WARNING | E_NOTICE);
        try {
            $bytes = $index = 0;
            $read = static function () use ($stream, &$bytes, &$index): array {
                $line = fgets($stream, self::MAX_LINE + 1);
                ++$index;
                if (!$line || !str_ends_with($line, "\n") || ($bytes += strlen($line)) > self::MAX_BYTES) {
                    throw new \UnexpectedValueException('Incomplete or oversized report.');
                }
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                // Canonical lines also reject duplicate JSON keys and integer-to-double overflow.
                if (self::line($row) !== $line) throw new \UnexpectedValueException('Noncanonical record.');
                return $row;
            };
            $schedule = new BenchmarkSchedule($read());
            $report = $schedule->evaluate($read);
            if (fgetc($stream) !== false) throw new \UnexpectedValueException('Trailing evidence.');
            return $report;
        } catch (\Throwable $e) {
            throw new \UnexpectedValueException('Invalid F21 report at line '.$index, 0, $e);
        } finally {
            restore_error_handler();
            fclose($stream);
        }
    }
}
