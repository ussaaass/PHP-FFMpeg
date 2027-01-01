<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

/** @internal Exact IEEE 754 zero test for interleaved f64le pipe chunks. */
final class DigitalSilence
{
    private string $tail = '';
    private bool $zero = true;
    private int $count = 0;

    public function consume(string $chunk): void
    {
        $data = $this->tail.$chunk;
        $words = intdiv(strlen($data), 8);
        $this->tail = substr($data, 8*$words);
        $this->count += $words;
        if (!$this->zero || !$words) return;
        // String AND truncates to the shorter operand. Clear only the sign bit.
        $magnitude = $data & str_repeat("\xff\xff\xff\xff\xff\xff\xff\x7f", $words);
        $this->zero = strspn($magnitude, "\0") === strlen($magnitude);
    }

    public function complete(int $expected): bool
    {
        if ($this->tail !== '' || !$this->count || $this->count !== $expected) throw new \UnexpectedValueException('Incomplete PCM');
        return $this->zero;
    }
}
