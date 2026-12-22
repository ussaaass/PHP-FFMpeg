<?php

declare(strict_types=1);

// Clear lab writer. Input is the sealed, validated fixture index from ump-media-index.php.
function check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new DomainException($reason);
    }
}

function checkValue($value, int $depth, int &$remaining): void
{
    if (!is_array($value)) {
        check(is_null($value) || is_bool($value) || is_string($value) ||
            ((is_float($value) || is_int($value)) && is_finite($value) && abs($value) <= 9007199254740991), 'value');
        return;
    }
    check($depth <= 8 && count($value) === 2 && in_array($value[0], ['map', 'list'], true) && is_array($value[1]), 'container');
    $seen = [];
    foreach ($value[1] as $item) {
        check(--$remaining >= 0, 'entries');
        if ($value[0] === 'map') {
            check(is_array($item) && count($item) === 2 && is_string($item[0]), 'key');
            check(!isset($seen[$item[0]]), 'duplicate');
            $seen[$item[0]] = true;
            $item = $item[1];
        }
        checkValue($item, $depth + 1, $remaining);
    }
}

try {
    $input = json_decode(stream_get_contents(STDIN), false, 64, JSON_THROW_ON_ERROR);
    $index = $input->index;
    check($index->schemaVersion === 'draft-1' && $index->state === 'sealed', 'index');
    $custom = property_exists($input, 'custom') ? $input->custom : ['map', []];
    $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;
    check(is_array($custom) && ($custom[0] ?? null) === 'map', 'root');
    $remaining = 256;
    checkValue($custom, 1, $remaining);
    check(strlen(json_encode($custom, $flags)) <= 65536, 'kv bytes');
    $sizes = array_column($index->objects, 'lengthBytes', 'objectId');
    $tracks = [];
    $lengths = '';
    check(count($index->tracks) >= 1 && count($index->tracks) <= 64, 'tracks');
    foreach ($index->tracks as $track) {
        $groups = [];
        $group = -1;
        foreach (array_merge([$track->init], $track->segments) as $unit) {
            check($unit->encrypted === false && $unit->lengthBytes > 0 && $unit->lengthBytes <= 0xffffffff, 'unit');
            if ($group < 0 || $groups[$group][0] !== $unit->objectId) {
                $groups[++$group] = [$unit->objectId, $sizes[$unit->objectId], 0];
                $offset = 0;
            }
            check($unit->offsetBytes === $offset, 'offset');
            $offset += $unit->lengthBytes;
            ++$groups[$group][2];
            $lengths .= pack('V', $unit->lengthBytes);
        }
        $trim = $track->kind === 'audio' ? [$track->sampleRate, $track->primingSamples, $track->paddingSamples] : null;
        $tracks[] = [$track->trackId, $track->segments[0]->sequence, $track->timescale, $track->durationTicks, $trim, $groups];
    }
    $header = json_encode(['ump-clear-lab', 1, $index->versionId, $tracks, $custom], $flags);
    check(strlen($header) <= 2097152 && strlen($lengths) <= 2000000, 'size');
    echo pack('V', strlen($header)), $header, $lengths;
} catch (DomainException | JsonException $e) {
    fwrite(STDERR, $e->getMessage());
    exit(2);
}
