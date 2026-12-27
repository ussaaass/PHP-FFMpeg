<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use Symfony\Component\Process\Process;

/** @internal Strict hardware output and its fragment contract. */
final class VideoToolbox
{
    public ?int $sessionStatus = null;

    public const DECODE_BACKENDS = ['videotoolbox-pipeline', 'videotoolbox-lanczos'];

    public function __construct(public string $encoder, private string $source, private int $gop,
        private int $bitrate, private int $frameTicks, private int $frames) {}

    public function arguments(): array
    {
        return ['-c:v', $this->encoder, '-allow_sw', '0', '-bf', '0', '-g', (string) $this->gop,
            '-force_key_frames', 'expr:gte(n,n_forced*'.$this->gop.')', '-b:v', (string) $this->bitrate];
    }

    public function probe(string $binary, float $timeout): bool
    {
        $trial = new Process(array_merge([$binary, '-v', 'error', '-nostdin', '-f', 'lavfi', '-i', $this->source,
            '-frames:v', '8'], $this->arguments(), ['-progress', 'pipe:1', '-f', 'null', '-']));
        $this->runTrial($trial, $timeout);
        return $trial->isSuccessful() && preg_match('/^frame=8$/m', $trial->getOutput()) && str_contains($trial->getOutput(), 'progress=end');
    }

    /** Exercise the real shared filter graph. Each output is separately capped at the same frame count. */
    public function probePipeline(string $binary, float $timeout, array $input, array $jobs): bool
    {
        $count = min(8, $this->frames);
        $args = array_merge([$binary, '-v', 'error', '-nostdin'], $input);
        foreach ($jobs as $job) {
            $args = array_merge($args, $job['arguments'], ['-frames:v', (string) $count, '-f', 'framecrc', 'pipe:1']);
        }
        $trial = new Process($args);
        $this->runTrial($trial, $timeout);
        return $trial->isSuccessful() && preg_match_all('/^0,.*0x[0-9a-f]+/m', $trial->getOutput()) === $count * count($jobs);
    }

    private function runTrial(Process $trial, float $timeout): void
    {
        $this->sessionStatus = null;
        $trial->setTimeout(min(15, $timeout));
        $trial->run();
        $diagnostic = $trial->getErrorOutput();
        // FFmpeg emits secondary "Invalid argument" lines when draining a failed session.
        // Only the primary encoder diagnostic can authorize a retry.
        // Reject mixed causes. A secondary muxer failure cannot prove that the device alone failed.
        if (preg_match('/permission denied|operation not permitted|input\/output error|no such file|invalid data|'
            .'invalid (?:parameter|option)|unrecognized option|timed? out|authentication failed|access denied|'
            .'no space left|error opening input|failed to open input|cancelled|interrupted/i', $diagnostic)) return;
        if (!$trial->isSuccessful() && !$trial->hasBeenSignaled()
            && preg_match('/\A(?:\[(?:h264|hevc)_videotoolbox @ 0x[0-9a-f]+\] )?Cannot create compression session:\s*(-?[1-9]\d{0,8})\h*\r?$/m', $diagnostic, $match)) {
            $this->sessionStatus = (int) $match[1];
        }
    }

    public function check(string $data, array $parsed, int $sequence): void
    {
        $count = min($this->gop, $this->frames - $sequence * $this->gop);
        $packets = $parsed['packets'];
        if ($count < 1 || count($packets) !== $count || $parsed['packetTicks'] !== $count * $this->frameTicks) {
            throw new \UnexpectedValueException(sprintf('%s fragment %d: expected %d frames at %d ticks, got %d frames in %d ticks.',
                $this->encoder, $sequence, $count, $this->frameTicks, count($packets), $parsed['packetTicks']));
        }
        // Fmp4Timeline requires a final mdat exactly covered by sample sizes.
        $pos = strlen($data);
        foreach ($packets as [$dts, $pts, $duration, $size]) {
            if ($dts !== $pts || $duration !== $this->frameTicks) throw new \UnexpectedValueException('Unexpected VideoToolbox frame timing.');
            $pos -= $size;
        }
        Fmp4Timeline::checkIdr($data, $pos, $packets[0][3], $this->encoder === 'hevc_videotoolbox');
    }
}
