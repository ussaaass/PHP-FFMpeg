<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\UnitProtector;

/** A completed release. Persist separately from credentials, descriptors and delivery receipts. */
final class MediaIndex implements \JsonSerializable
{
    /** @internal */
    public function __construct(private ReleasePlan $plan, private array $tracks, private array $sizes, private bool $protected = false)
    {
        $used = [];
        foreach ($plan->tracks() as $id => $spec) {
            $track = $tracks[$id] ?? [];
            if (!$track || !$track['segments'] || array_intersect_key($track, $spec) !== $spec) {
                throw new \UnexpectedValueException('Track declaration mismatch.');
            }
            $previous = null;
            $presented = 0;
            foreach (array_merge([$track['init']], $track['segments']) as $i => $unit) {
                $key = $unit['objectId'];
                if (($previous !== $key && isset($used[$key])) || $unit['offsetBytes'] !== ($used[$key] ?? 0)
                    || $unit['lengthBytes'] < 1 || $unit['lengthBytes'] > ($sizes[$key] ?? 0) - $unit['offsetBytes']) {
                    throw new \UnexpectedValueException('Invalid object range.');
                }
                $used[$key] = $unit['offsetBytes'] + $unit['lengthBytes'];
                $previous = $key;
                if ($i) {
                    if ($unit['presentationStartTicks'] !== $presented || $unit['durationTicks'] < 1) {
                        throw new \UnexpectedValueException('Presentation discontinuity.');
                    }
                    $presented += $unit['durationTicks'];
                }
            }
            if ($presented !== $track['durationTicks']) {
                throw new \UnexpectedValueException('Presentation duration mismatch.');
            }
        }
        if (count($tracks) !== count($plan->tracks()) || count($used) !== count($sizes) || array_diff_assoc($sizes, $used)) {
            throw new \UnexpectedValueException('Unreferenced track or object bytes.');
        }
    }

    public function toJson(): string
    {
        return json_encode($this, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Read trusted storage only. Structural checks do not authenticate an index or verify object contents. */
    public static function fromJson(string $json, string $expectedVersionId, string $expectedProfile,
        int $maxBytes = 16777216, int $maxSegments = 500000): self
    {
        return MediaIndexReader::read($json, $expectedVersionId, $expectedProfile, $maxBytes, $maxSegments);
    }

    public function versionId(): string { return $this->plan->versionId(); }
    public function profile(): string { return $this->protected ? UnitProtector::PROFILE : 'clear'; }
    public function tracks(): array { return $this->tracks; }
    public function sizes(): array { return $this->sizes; }

    public function jsonSerialize(): array
    {
        return ['schemaVersion' => 1, 'profile' => $this->profile(), 'versionId' => $this->versionId(),
            'layout' => $this->plan->layout(), 'joinInit' => $this->plan->joinInit(), 'limit' => $this->plan->limit(),
            'objects' => $this->sizes, 'tracks' => $this->tracks];
    }
}
