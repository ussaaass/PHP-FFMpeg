<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\UnitProtector;

/** @internal Schema 1 reader for completed SDK releases. */
final class MediaIndexReader
{
    public static function read(string $json, string $version, string $profile, int $maxBytes, int $maxSegments): MediaIndex
    {
        if ($maxBytes < 1 || $maxSegments < 1 || strlen($json) > $maxBytes) {
            throw new \LengthException('Invalid or exceeded index budget.');
        }
        $data = self::fields(json_decode($json, false, 12, JSON_THROW_ON_ERROR),
            ['schemaVersion', 'profile', 'versionId', 'layout', 'joinInit', 'limit', 'objects', 'tracks']);
        $protected = $profile === UnitProtector::PROFILE;
        if ($data['schemaVersion'] !== 1 || $data['versionId'] !== $version || $data['profile'] !== $profile
            || (!$protected && $profile !== 'clear') || !is_bool($data['joinInit']) || !is_string($data['layout'])
            || ($data['limit'] !== null && !is_int($data['limit'])) || !$data['objects'] instanceof \stdClass
            || !$data['tracks'] instanceof \stdClass) {
            throw new \UnexpectedValueException('Invalid index schema, release or profile.');
        }
        $tracks = (array) $data['tracks'];
        $sizes = (array) $data['objects'];
        if (count($tracks) > 64) throw new \LengthException('Too many tracks.');
        foreach ($sizes as $size) self::number($size, 1);
        $specs = [];
        $remaining = $protected ? min($maxSegments, 50000 - count($tracks)) : $maxSegments;
        foreach ($tracks as $id => $raw) {
            $audio = ($raw->codec ?? null) === 'mp4a.40.2';
            $spec = ['codec', 'timescale', 'bandwidth', ...($audio ? ['name', 'language', 'channels', 'default'] : ['resolution'])];
            $track = self::fields($raw, [...$spec, 'init', 'segments', 'durationTicks', 'packetTicks',
                ...($audio ? ['primingSamples', 'paddingSamples', 'trimSource'] : [])]);
            if (!is_array($track['segments']) || !$track['segments']) throw new \UnexpectedValueException('Missing segment list.');
            $remaining -= count($track['segments']);
            if ($remaining < 0) throw new \LengthException('Too many segments.');
            $specs[$id] = array_intersect_key($track, array_flip($spec));
            $tracks[$id] = $track;
        }
        $plan = new ReleasePlan($version, $specs, $data['layout'], $data['joinInit'], $data['limit'],
            $protected ? 67108864 : ReleasePlan::MAX_SAFE, $maxSegments);
        unset($data, $raw, $track);
        foreach ($tracks as $id => &$track) self::validateTrack($plan, $id, $track);
        unset($track);
        return new MediaIndex($plan, $tracks, $sizes, $protected);
    }

    private static function validateTrack(ReleasePlan $plan, string $id, array &$track): void
    {
        $duration = self::number($track['durationTicks'], 1);
        $span = self::number($track['packetTicks'], 1);
        $priming = $padding = 0;
        if ($track['codec'] === 'mp4a.40.2') {
            $priming = self::number($track['primingSamples']);
            $padding = self::number($track['paddingSamples']);
            if (!in_array($track['trimSource'], ['encoder', 'decoded-control'], true)) {
                throw new \UnexpectedValueException('Invalid trim evidence.');
            }
        }
        if ($span !== $duration + $priming + $padding) throw new \UnexpectedValueException('Invalid track span.');
        $group = $size = $count = $cursor = 0;
        $sequence = null;
        $last = count($track['segments']) - 1;
        $range = ['objectId', 'offsetBytes', 'lengthBytes'];
        $fields = [...$range, 'sequence', 'startTicks', 'packetTicks', 'playlistTicks', 'presentationStartTicks', 'durationTicks'];
        for ($i = -1; $i <= $last; ++$i) {
            $init = $i < 0;
            $unit = $init ? self::fields($track['init'], $range) : self::fields($track['segments'][$i], $fields);
            $length = self::number($unit['lengthBytes'], 1);
            if ($plan->splitBefore($size, $length)) {
                ++$group;
                $size = $count = 0;
            }
            if ($unit['objectId'] !== $plan->versionId().'/'.$id.'/'.$group.'.m4s' || $unit['offsetBytes'] !== $size
                || $length > ($init ? 1048576 : $plan->maxUnitBytes()) || $length > ReleasePlan::MAX_SAFE - $size) {
                throw new \UnexpectedValueException('Invalid index layout.');
            }
            $size += $length;
            if ($init) {
                $track['init'] = $unit;
            } else {
                ++$count;
                $ticks = self::number($unit['packetTicks'], 1);
                $start = max(0, $cursor - $priming);
                $end = min($duration, $cursor + $ticks - $priming);
                $sequence ??= self::number($unit['sequence']);
                if ($sequence > ReleasePlan::MAX_SAFE || $unit['sequence'] !== $sequence || $unit['startTicks'] !== $cursor
                    || $ticks > $span - $cursor || $end <= $start || $unit['presentationStartTicks'] !== $start
                    || $unit['durationTicks'] !== $end - $start || $unit['playlistTicks'] !== $ticks - ($i === $last ? $padding : 0)) {
                    throw new \UnexpectedValueException('Invalid index timeline.');
                }
                ++$sequence;
                $cursor += $ticks;
                $track['segments'][$i] = $unit;
            }
            if ($plan->sealAfter($init, $count, $size)) {
                ++$group;
                $size = $count = 0;
            }
        }
        if ($cursor !== $span) throw new \UnexpectedValueException('Incomplete track.');
    }

    private static function fields($value, array $fields): array
    {
        if (!$value instanceof \stdClass || count((array) $value) !== count($fields)
            || array_diff($fields, array_keys((array) $value))) {
            throw new \UnexpectedValueException('Invalid index fields.');
        }
        return (array) $value;
    }

    private static function number($value, int $minimum = 0): int
    {
        if (!is_int($value) || $value < $minimum || $value > ReleasePlan::MAX_SAFE) {
            throw new \UnexpectedValueException('Invalid index integer.');
        }
        return $value;
    }
}
