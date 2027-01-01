<?php

declare(strict_types=1);

namespace FFMpeg\Clipping;

/** Nonnegative ticks at a common integer frequency. */
final class Interval implements \JsonSerializable
{
    private function __construct(private int $start, private ?int $end, private int $hz) {}

    public static function ticks(mixed $start, mixed $end, mixed $hz): self
    {
        if (!is_int($hz) || $hz < 1 || $hz > 1000000000 || !is_int($start) || $start < 0
            || ($end !== null && (!is_int($end) || $end <= $start))) {
            throw new \InvalidArgumentException('Expected [start,end) in integer ticks');
        }
        self::checked(($end ?? $start) * 1000);

        return new self($start, $end, $hz);
    }

    public static function duration(mixed $start, mixed $length, mixed $hz): self
    {
        if (!is_int($start) || !is_int($length)) throw new \InvalidArgumentException('Integer ticks required');

        return self::ticks($start, self::checked($start + $length), $hz);
    }

    public static function milliseconds(mixed $start, mixed $end = null): self
    {
        return self::ticks($start, $end, 1000);
    }

    public static function microseconds(mixed $start, mixed $end = null): self
    {
        return self::ticks($start, $end, 1000000);
    }

    /** @internal Exact absolute milliseconds as two numerators and a denominator. */
    public function absolute(int $origin): array
    {
        $offset = self::checked($origin * $this->hz);

        return [self::checked($offset + 1000 * $this->start),
            $this->end === null ? null : self::checked($offset + 1000 * $this->end), $this->hz];
    }

    /** @internal PHP promotes integer overflow to float. */
    public static function checked(mixed $value): int
    {
        if (!is_int($value)) throw new \OverflowException('Clock range exceeded');

        return $value;
    }

    public function jsonSerialize(): array
    {
        return ['start'=>$this->start, 'end'=>$this->end, 'ticksPerSecond'=>$this->hz];
    }
}
