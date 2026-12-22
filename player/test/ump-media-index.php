<?php

declare(strict_types=1);

// Research fixture only: clear, contiguous, single-stream fMP4, no B-frames or discontinuities.
function requireIndex(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new DomainException($reason);
    }
}

function integer($value, int $min = 0): int
{
    requireIndex(is_int($value) && $value >= $min && $value <= 9007199254740991, 'integer');
    return $value;
}

function buildIndex(array $facts): array
{
    $tracks = [];
    foreach ($facts['tracks'] as $track) {
        $scale = $track['timescale'];
        $start = $track['segments'][0]['startTicks'];
        $audio = $track['kind'] === 'audio';
        $head = $audio ? $track['primingSamples'] : 0;
        $valid = $track['durationTicks'];
        $cursor = 0;
        foreach ($track['segments'] as $i => $segment) {
            $from = $segment['startTicks'] - $start - $head;
            $to = $from + $segment['packetTicks'];
            $track['segments'][$i]['presentationStartTicks'] = max(0, $from);
            $track['segments'][$i]['durationTicks'] = min($valid, $to) - max(0, $from);
            $cursor += $segment['packetTicks'];
        }
        $track['packetTicks'] = $cursor;
        if ($audio) {
            requireIndex($scale === $track['sampleRate'], 'audio timescale');
            $track['paddingSamples'] = $cursor - $valid - $head;
        }
        $tracks[] = $track;
    }
    return ['schemaVersion' => 'draft-1', 'state' => 'sealed', 'versionId' => $facts['versionId'],
        'layout' => $facts['layout'], 'objects' => $facts['objects'], 'tracks' => $tracks, 'variants' => $facts['variants']];
}

function validateIndex(array $index): void
{
    requireIndex($index['schemaVersion'] === 'draft-1' && $index['state'] === 'sealed', 'profile');
    requireIndex(is_string($index['versionId']) && $index['versionId'] !== '', 'version');
    requireIndex(in_array($index['layout'], ['separate', 'single', 'grouped', 'bytes'], true), 'layout');
    $sizes = $used = $owners = $ids = $groups = [];
    foreach ($index['objects'] as $object) {
        $id = $object['objectId'];
        requireIndex(!isset($sizes[$id]), 'duplicate object');
        $sizes[$id] = integer($object['lengthBytes'], 1);
    }
    foreach ($index['tracks'] as $track) {
        $trackId = $track['trackId'];
        requireIndex(!isset($ids[$trackId]) && !empty($track['segments']), 'track');
        $ids[$trackId] = $track['kind'];
        $scale = integer($track['timescale'], 1);
        $valid = integer($track['durationTicks'], 1);
        $head = $tail = 0;
        if ($track['kind'] === 'audio') {
            requireIndex($track['sampleRate'] === $scale && $track['trimSource'] === 'synthetic-control', 'trim evidence');
            $head = integer($track['primingSamples']);
            $tail = integer($track['paddingSamples']);
            if (isset($track['groupId'])) {
                $groups[$track['groupId']] = true;
            }
        } else {
            requireIndex($track['kind'] === 'video', 'kind');
        }
        $sn = integer($track['segments'][0]['sequence']);
        $base = integer($track['segments'][0]['startTicks']);
        $encoded = $presented = 0;
        $previous = null;
        foreach (array_merge([$track['init']], $track['segments']) as $i => $unit) {
            $id = $unit['objectId'];
            requireIndex(isset($sizes[$id]) && $unit['encrypted'] === false, 'object');
            if ($previous !== $id) {
                requireIndex(!isset($owners[$id]), 'object reuse');
                requireIndex($i === 0 || $index['layout'] !== 'single', 'single');
                $owners[$id] = $trackId;
                $previous = $id;
            } else {
                requireIndex($index['layout'] !== 'separate', 'separate');
            }
            $offset = integer($unit['offsetBytes']);
            requireIndex($offset === ($used[$id] ?? 0), 'offset');
            $used[$id] = integer($offset + integer($unit['lengthBytes'], 1));
            requireIndex($used[$id] <= $sizes[$id], 'bounds');
            if (!$i) {
                requireIndex($unit['type'] === 'init' && !array_key_exists('sequence', $unit), 'init');
                continue;
            }
            requireIndex($unit['type'] === 'media' && integer($unit['sequence']) === $sn++, 'sequence');
            requireIndex(integer($unit['startTicks']) === $base + $encoded, 'packet gap');
            $encoded = integer($encoded + integer($unit['packetTicks'], 1));
            requireIndex(integer($unit['presentationStartTicks']) === $presented, 'presentation gap');
            $presented += integer($unit['durationTicks'], 1);
            requireIndex($presented === min($valid, $encoded - $head), 'trim');
            integer($unit['playlistTicks'], 1);
        }
        requireIndex($presented === $valid && $encoded === $track['packetTicks'] && $encoded === $head + $valid + $tail, 'duration');
    }
    requireIndex($ids && count($used) === count($sizes) && !array_diff_assoc($sizes, $used), 'coverage');
    foreach ($index['variants'] as $variant) {
        requireIndex(($ids[$variant['videoTrackId']] ?? null) === 'video' && isset($groups[$variant['audioGroupId']]), 'variant');
    }
}

function render(array $index, array $uris, bool $presentation): array
{
    $ticks = $presentation ? 'durationTicks' : 'playlistTicks';
    $target = 1;
    foreach ($index['tracks'] as $track) {
        $max = max(array_column($track['segments'], $ticks));
        $target = max($target, 1 + intdiv($max - 1, $track['timescale']));
    }
    $lists = [];
    $ranged = $index['layout'] !== 'separate';
    foreach ($index['tracks'] as $track) {
        $lines = ['#EXTM3U', '#EXT-X-VERSION:7', '#EXT-X-TARGETDURATION:' . $target,
            '#EXT-X-PLAYLIST-TYPE:VOD', '#EXT-X-MEDIA-SEQUENCE:' . $track['segments'][0]['sequence']];
        foreach (array_merge([$track['init']], $track['segments']) as $unit) {
            $uri = $uris[$unit['objectId']] ?? '';
            requireIndex(is_string($uri) && $uri !== '' && !preg_match('/[\x00-\x20"#]/', $uri), 'uri');
            $range = $unit['lengthBytes'] . '@' . $unit['offsetBytes'];
            if ($unit['type'] === 'init') {
                $lines[] = '#EXT-X-MAP:URI="' . $uri . '"' . ($ranged ? ',BYTERANGE="' . $range . '"' : '');
                continue;
            }
            $lines[] = sprintf('#EXTINF:%.6F,', $unit[$ticks] / $track['timescale']);
            if ($ranged) {
                $lines[] = '#EXT-X-BYTERANGE:' . $range;
            }
            $lines[] = $uri;
        }
        $lists[$track['trackId']] = implode("\n", $lines) . "\n#EXT-X-ENDLIST\n";
    }
    return $lists;
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

try {
    $request = json_decode(stream_get_contents(STDIN), true, 64, JSON_THROW_ON_ERROR);
    $index = isset($request['facts']) ? buildIndex($request['facts']) : $request['index'];
    validateIndex($index);
    if (isset($request['index'])) {
        requireIndex($request['expectedVersion'] === $index['versionId'], 'version');
    }
    $output = isset($request['facts']) ? $index : render($index, $request['uris'], $request['presentation']);
    echo json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
} catch (DomainException $error) {
    fwrite(STDERR, $error->getMessage());
    exit(2);
}
