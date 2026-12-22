<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** Mutable builder. Stream numbers are absolute FFprobe indices. */
final class TranscodePlan
{
    private string $path = '';
    private ?int $videoStream = null;
    private ?array $fps = null;
    private int $micros = 4000000;
    private array $outputs = [];
    private string $layout = 'separate';
    private ?int $limit = null;
    private bool $join = false;

    private function __construct(private string $versionId) {}

    public static function create(string $versionId): self { return new self($versionId); }

    public function source(string $path, ?int $videoStream = null): self
    {
        $this->path = $path;
        $this->videoStream = $videoStream;
        return $this;
    }

    public function frameRate(int $numerator, int $denominator = 1): self
    {
        $this->fps = [$numerator, $denominator];
        return $this;
    }

    public function segmentDuration(float $seconds): self
    {
        if (!is_finite($seconds) || $seconds < 0.1 || $seconds > 600) {
            throw new \InvalidArgumentException('Expected a segment duration between 0.1 and 600 seconds.');
        }
        $this->micros = (int) round($seconds * 1000000);
        return $this;
    }

    public function video(string $id, string $codec, int $height, int $bitrate, bool $copy = false): self
    {
        if (!in_array($codec, ['h264', 'hevc'], true) || $height < 16 || $height > 8192 || $height % 2) {
            throw new \InvalidArgumentException('Expected h264 or hevc and an even height in [16, 8192].');
        }
        return $this->add($id, compact('codec', 'height', 'bitrate') + ($copy ? ['copy' => true] : []));
    }

    public function audio(string $id, int $stream, string $language, bool $default = false, ?string $name = null,
        int $sampleRate = 48000, int $channels = 2, int $bitrate = 128000, bool $copy = false): self
    {
        if ($stream < 0 || !in_array($sampleRate, [44100, 48000], true) || !in_array($channels, [1, 2], true)) {
            throw new \InvalidArgumentException('Expected an AAC source index, 44100 or 48000 Hz and mono or stereo.');
        }
        $name ??= $language;
        return $this->add($id, compact('stream', 'language', 'default', 'name', 'sampleRate', 'channels', 'bitrate')
            + ($copy ? ['copy' => true] : []));
    }

    /** Try stream copy first for a declared encoding target, retaining its encoding settings as fallback. */
    public function preferCopy(string $id): self
    {
        if (!isset($this->outputs[$id]) || !empty($this->outputs[$id]['copy'])) {
            throw new \InvalidArgumentException('Expected an existing encoding target.');
        }
        $this->outputs[$id]['copy'] = $this->outputs[$id]['preferCopy'] = true;
        return $this;
    }

    private function add(string $id, array $output): self
    {
        if (isset($this->outputs[$id]) || count($this->outputs) >= 64 || $output['bitrate'] < 1 || $output['bitrate'] > 1000000000) {
            throw new \InvalidArgumentException('Duplicate output or invalid track/bitrate budget.');
        }
        $this->outputs[$id] = $output;
        return $this;
    }

    public function groupBySegments(int $count): self { return $this->layout('grouped', $count); }
    public function groupByBytes(int $bytes): self { return $this->layout('bytes', $bytes); }
    public function singleFile(): self { return $this->layout('single'); }
    public function separate(): self { return $this->layout('separate'); }
    public function joinInit(bool $join = true): self { $this->join = $join; return $this; }

    private function layout(string $layout, ?int $limit = null): self
    {
        $this->layout = $layout;
        $this->limit = $limit;
        return $this;
    }

    /** @internal Snapshot before invoking any callbacks. */
    public function definition(): array { return get_object_vars($this); }
}
