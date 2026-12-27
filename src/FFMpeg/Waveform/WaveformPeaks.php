<?php

declare(strict_types=1);

namespace FFMpeg\Waveform;

use FFMpeg\Driver\FFMpegDriver;
use FFMpeg\Exception\InvalidArgumentException;
use FFMpeg\Exception\RuntimeException;
use FFMpeg\FFProbe;

final class WaveformPeaks
{
    private const PROBE_LIMIT = 1048576;

    private function __construct(
        private string $path,
        private string $binary,
        private float $timeout,
        private array $metadata,
        private int $numerator,
        private int $denominator
    ) {
    }

    public static function open(
        string $path,
        ?PeakOptions $options = null,
        ?FFMpegDriver $driver = null,
        ?FFProbe $probe = null
    ): self {
        $source = !str_contains($path, "\0") ? realpath($path) : false;
        if ($source === false || !is_file($source) || !is_readable($source)) {
            throw new InvalidArgumentException('Waveform peaks require a readable local file.');
        }
        $options ??= PeakOptions::perSecond();
        $driver ??= FFMpegDriver::create();
        $probe ??= FFProbe::create();
        $timeout = $options->timeoutSeconds() ?? (float) $driver->getConfiguration()->get('timeout');
        // The Driver treats zero as no limit. The optional peaks operation always has a deadline.
        if ($timeout <= 0 || !is_finite($timeout)) {
            $timeout = 300.0;
        }
        $stream = self::probe($source, $probe, $options->streamIndex(), $timeout);
        $rate = filter_var($stream['sample_rate'] ?? null, FILTER_VALIDATE_INT);
        $channels = $stream['channels'] ?? 0;
        if ($rate === false || $rate < 1 || !is_int($channels) || $channels < 1 || $channels > 64) {
            throw new RuntimeException('Waveform audio stream is missing a valid sample rate or supported channel count.');
        }
        [$numerator, $denominator] = $options->windowRatio($rate);
        $layout = $stream['channel_layout'] ?? null;
        $positions = self::positions($layout, $channels);
        $metadata = [
            'schema' => 1, 'sampleRate' => $rate, 'channelCount' => $channels, 'channelLayout' => $layout,
            'channels' => $positions, 'streamIndex' => $stream['index'], 'resolution' => $options->resolution(),
            'peakFormat' => 'signed-f64-full-scale', 'timeUnit' => 'seconds',
            'sourceStartSeconds' => is_numeric($stream['start_time'] ?? null) ? (float) $stream['start_time'] : null,
        ];

        return new self($source, $driver->getProcessBuilderFactory()->getBinary(), $timeout, $metadata, $numerator, $denominator);
    }

    public function metadata(): array
    {
        return $this->metadata;
    }

    /** @return \Generator<int, PeakWindow, mixed, array{complete: true, frames: int, windows: int, pcmBytes: int}> */
    public function windows(): \Generator
    {
        $started = hrtime(true);
        $pcm = new PcmWindows($this->metadata['sampleRate'], $this->metadata['channelCount'], $this->numerator, $this->denominator);
        $command = [$this->binary, '-nostdin', '-v', 'error', '-xerror', '-protocol_whitelist', 'file,pipe',
            '-guess_layout_max', '0', '-i', $this->path, '-map', '0:'.$this->metadata['streamIndex'],
            '-c:a', 'pcm_f64le', '-f', 'f64le', 'pipe:1'];
        $bytes = $frames = $windows = 0;
        foreach (PipedProcess::read($command, $started, $this->timeout, 'decode') as $chunk) {
            $bytes += strlen($chunk);
            foreach ($pcm->push($chunk) as $window) {
                $frames += $window->frameCount();
                ++$windows;
                yield $window->index() => $window;
                PipedProcess::checkTimeout($started, $this->timeout, 'decode');
            }
        }
        $tail = $pcm->finish();
        if ($tail !== null) {
            $frames += $tail->frameCount();
            ++$windows;
            yield $tail->index() => $tail;
        }

        PipedProcess::checkTimeout($started, $this->timeout, 'decode');

        return ['complete' => true, 'frames' => $frames, 'windows' => $windows, 'pcmBytes' => $bytes];
    }

    /** Return null after an intentional stop (callback returns false). */
    public function consume(callable $consumer): ?array
    {
        $windows = $this->windows();
        try {
            foreach ($windows as $window) {
                try {
                    $keepGoing = $consumer($window);
                } catch (\Throwable $exception) {
                    // Unwind the suspended generator even when the exception trace retains the loop.
                    $windows->throw($exception);
                    throw $exception;
                }
                if ($keepGoing === false) {
                    return null;
                }
            }

            return $windows->getReturn();
        } finally {
            unset($windows);
        }
    }

    /** Collect all windows. Prefer windows() or consume() for large outputs. */
    public function collect(): array
    {
        $windows = $this->windows();
        $results = iterator_to_array($windows);

        return ['metadata' => $this->metadata(), 'windows' => $results, 'summary' => $windows->getReturn()];
    }

    private static function probe(string $source, FFProbe $probe, ?int $index, float $timeout): array
    {
        $binary = $probe->getFFProbeDriver()->getProcessBuilderFactory()->getBinary();
        $command = [$binary, '-v', 'error', '-protocol_whitelist', 'file', '-select_streams', 'a',
            '-show_entries', 'stream=index,sample_rate,channels,channel_layout,start_time', '-of', 'json', $source];
        $output = '';
        foreach (PipedProcess::read($command, hrtime(true), $timeout, 'probe') as $chunk) {
            $output .= $chunk;
            if (strlen($output) > self::PROBE_LIMIT) {
                throw new RuntimeException('Waveform probe output exceeded 1 MiB.');
            }
        }
        $data = json_decode($output, true);
        if (!isset($data['streams']) || !is_array($data['streams'])) {
            throw new RuntimeException('Waveform probe returned invalid stream metadata.');
        }
        foreach ($data['streams'] as $stream) {
            if (isset($stream['index']) && is_int($stream['index']) && ($index === null || $stream['index'] === $index)) {
                return $stream;
            }
        }

        throw new InvalidArgumentException($index === null ? 'No audio stream found.' : "No audio stream with index {$index}.");
    }

    /** Documented FFmpeg native layout orders; preserve indices for other layouts. */
    private static function positions(?string $layout, int $channels): array
    {
        $names = match ($layout) {
            'mono' => ['FC'],
            'stereo' => ['FL', 'FR'],
            '2.1' => ['FL', 'FR', 'LFE'],
            'quad' => ['FL', 'FR', 'BL', 'BR'],
            '5.1' => ['FL', 'FR', 'FC', 'LFE', 'BL', 'BR'],
            '5.1(side)' => ['FL', 'FR', 'FC', 'LFE', 'SL', 'SR'],
            '7.1' => ['FL', 'FR', 'FC', 'LFE', 'BL', 'BR', 'SL', 'SR'],
            default => [],
        };
        $positions = [];
        for ($index = 0; $index < $channels; ++$index) {
            $positions[] = ['index' => $index, 'position' => count($names) === $channels ? $names[$index] : null];
        }

        return $positions;
    }
}
