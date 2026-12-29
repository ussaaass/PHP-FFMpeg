<?php

declare(strict_types=1);

namespace FFMpeg\Waveform;

use FFMpeg\Exception\RuntimeException;

/** @internal Reduces bounded, arbitrarily split interleaved f64le chunks. */
final class PcmWindows
{
    private string $pending = '';
    private int $frames = 0;
    private int $start = 0;
    private int $index = 0;
    private int $remainder = 0;
    private int $target;
    private int $frameBytes;
    private int $whole;
    private int $fraction;
    private array $min;
    private array $max;

    public function __construct(
        private int $sampleRate,
        private int $channels,
        int $numerator,
        private int $denominator
    ) {
        $this->frameBytes = 8 * $channels;
        $this->whole = intdiv($numerator, $denominator);
        $this->fraction = $numerator % $denominator;
        $this->resetWindow();
    }

    /** @return \Generator<int, PeakWindow> */
    public function push(string $bytes): \Generator
    {
        $data = $this->pending.$bytes;
        $length = strlen($data);
        $aligned = $length - $length % $this->frameBytes;
        $this->pending = substr($data, $aligned);
        for ($offset = 0; $offset < $aligned;) {
            $count = min($this->target - $this->frames, intdiv($aligned - $offset, $this->frameBytes));
            $samples = unpack('e'.($count * $this->channels), $data, $offset);
            // Reducing each channel separately avoids updating the state arrays for every scalar.
            for ($channel = 0; $channel < $this->channels; ++$channel) {
                $min = $this->min[$channel];
                $max = $this->max[$channel];
                $end = count($samples);
                for ($i = $channel + 1; $i <= $end; $i += $this->channels) {
                    $value = $samples[$i];
                    if (!is_finite($value)) {
                        throw new RuntimeException('Waveform PCM contains a nonfinite sample.');
                    }
                    if ($value < $min) {
                        $min = $value;
                    }
                    if ($value > $max) {
                        $max = $value;
                    }
                }
                $this->min[$channel] = $min;
                $this->max[$channel] = $max;
            }
            $offset += $count * $this->frameBytes;
            $this->frames += $count;
            if ($this->frames === $this->target) {
                $window = $this->window();
                $this->start += $this->frames;
                ++$this->index;
                $this->resetWindow();
                yield $window->index() => $window;
            }
        }
    }

    public function finish(): ?PeakWindow
    {
        if ($this->pending !== '') {
            throw new RuntimeException('Waveform PCM ended inside a sample frame.');
        }

        return $this->frames === 0 ? null : $this->window();
    }

    private function window(): PeakWindow
    {
        return new PeakWindow($this->index, $this->start, $this->frames, $this->sampleRate, $this->min, $this->max);
    }

    private function resetWindow(): void
    {
        $this->frames = 0;
        $this->min = array_fill(0, $this->channels, INF);
        $this->max = array_fill(0, $this->channels, -INF);
        $this->target = $this->whole;
        $this->remainder += $this->fraction;
        if ($this->remainder >= $this->denominator) {
            ++$this->target;
            $this->remainder -= $this->denominator;
        }
    }
}
