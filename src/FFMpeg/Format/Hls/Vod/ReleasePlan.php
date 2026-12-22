<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** One immutable release. Track IDs are scoped to the release. */
final class ReleasePlan
{
    public const MAX_SAFE = 9007199254740991;

    /** @param array<string, array> $tracks See the VOD SDK specification for the track schema. */
    public function __construct(
        private string $versionId,
        private array $tracks,
        private string $layout,
        private bool $joinInit,
        private ?int $limit = null,
        private int $maxUnitBytes = 67108864,
        private int $maxSegments = 500000
    ) {
        if (PHP_INT_SIZE < 8 || !self::identifier($versionId) || !$tracks || count($tracks) > 64
            || !in_array($layout, ['single', 'separate', 'grouped', 'bytes'], true)
            || (in_array($layout, ['grouped', 'bytes'], true) ? ($limit === null || $limit < 1 || $limit > self::MAX_SAFE) : $limit !== null)
            || $maxUnitBytes < 1 || $maxUnitBytes > self::MAX_SAFE || $maxSegments < 1) {
            throw new \InvalidArgumentException('Invalid release identity, layout or budget.');
        }
        $names = [];
        $default = false;
        foreach ($tracks as $id => $track) {
            if (!is_string($id) || !self::identifier($id) || !is_array($track)
                || !is_int($track['timescale'] ?? null) || $track['timescale'] < 1 || $track['timescale'] > 1000000000
                || !is_int($track['bandwidth'] ?? null) || $track['bandwidth'] < 1 || $track['bandwidth'] > 4294967295
                || !is_string($track['codec'] ?? null)) {
                throw new \InvalidArgumentException('Invalid track declaration.');
            }
            if ($track['codec'] === 'mp4a.40.2') {
                $name = $track['name'] ?? null;
                if (!is_string($name) || !preg_match('/^[^"\x00-\x1f\x7f]+$/uD', $name) || isset($names[$name])
                    || !is_string($track['language'] ?? null) || !preg_match('/^[a-zA-Z0-9-]+$/D', $track['language'])
                    || !is_bool($track['default'] ?? null) || ($default && $track['default'])
                    || !is_int($track['channels'] ?? null) || $track['channels'] < 1 || $track['channels'] > 8) {
                    throw new \InvalidArgumentException('Invalid or duplicate audio rendition.');
                }
                $names[$name] = true;
                $default = $default || $track['default'];
                $allowed = ['channels', 'language', 'name', 'default'];
            } else {
                if (!preg_match('/^(avc1\.[a-fA-F0-9]{6}|hvc1\.[a-zA-Z0-9.]+)$/D', $track['codec'])
                    || !is_string($track['resolution'] ?? null) || !preg_match('/^[1-9]\d*x[1-9]\d*$/D', $track['resolution'])) {
                    throw new \InvalidArgumentException('Unsupported video rendition.');
                }
                $allowed = ['resolution'];
            }
            if (array_diff(array_keys($track), $allowed, ['timescale', 'codec', 'bandwidth'])) {
                throw new \InvalidArgumentException('Unknown track field.');
            }
        }
    }

    private static function identifier(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$/D', $value);
    }

    /** @internal Shared by the writer and the persisted index reader. */
    public function splitBefore(int $size, int $length): bool
    {
        return $this->layout === 'bytes' && $size > 0 && $length > $this->limit - $size;
    }

    /** @internal Init contributes bytes but never counts as a media fragment. */
    public function sealAfter(bool $init, int $count, int $size): bool
    {
        return ($init && !$this->joinInit) || (!$init && $this->layout === 'separate')
            || ($this->layout === 'grouped' && $count === $this->limit)
            || ($this->layout === 'bytes' && $size >= $this->limit);
    }

    /** @internal Resolve an encoder's actual profile and level without changing the caller's plan. */
    public function withVideoCodec(string $id, string $codec): self
    {
        $tracks = $this->tracks;
        $tracks[$id]['codec'] = $codec;
        return new self($this->versionId, $tracks, $this->layout, $this->joinInit, $this->limit, $this->maxUnitBytes, $this->maxSegments);
    }

    public function versionId(): string { return $this->versionId; }
    public function tracks(): array { return $this->tracks; }
    public function layout(): string { return $this->layout; }
    public function joinInit(): bool { return $this->joinInit; }
    public function limit(): ?int { return $this->limit; }
    public function maxUnitBytes(): int { return $this->maxUnitBytes; }
    public function maxSegments(): int { return $this->maxSegments; }
}
