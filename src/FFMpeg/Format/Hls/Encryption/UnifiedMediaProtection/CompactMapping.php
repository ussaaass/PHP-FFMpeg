<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection;

/** @internal Revision 2 writer for the SDK's contiguous object numbering only. */
final class CompactMapping
{
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    public static function custom(array $values): array
    {
        $remaining = 256;
        $typed = self::value($values, 1, $remaining);
        if (strlen(json_encode($typed, self::JSON)) > 65536) {
            throw new \LengthException('Custom data exceeds byte budget.');
        }
        return $typed;
    }

    /** Validate revision 1 custom data with the same limits as revision 2. */
    public static function legacyCustom(array $values): array
    {
        $remaining = 256;
        self::value($values, 1, $remaining);
        if (strlen(json_encode((object) $values, self::JSON)) > 65536) throw new \LengthException('Custom data exceeds byte budget.');
        return $values;
    }

    private static function value($value, int $depth, int &$remaining)
    {
        if (!is_array($value)) {
            if ($value === null || is_string($value) || is_bool($value)
                || ((is_int($value) || is_float($value)) && is_finite($value) && abs($value) <= 9007199254740991)) {
                return $value;
            }
            throw new \InvalidArgumentException('Unsupported custom value.');
        }
        if ($depth > 8 || ($remaining -= count($value)) < 0) {
            throw new \LengthException('Custom data exceeds container budget.');
        }
        $list = $depth > 1 && array_values($value) === $value;
        $items = [];
        foreach ($value as $key => $item) {
            if (!$list && !is_string($key)) {
                throw new \InvalidArgumentException('Custom map keys must be strings.');
            }
            $encoded = self::value($item, $depth + 1, $remaining);
            $items[] = $list ? $encoded : [$key, $encoded];
        }
        return [$list ? 'list' : 'map', $items];
    }

    public static function encode(string $release, array $rows, array $custom): string
    {
        if (!$rows || count($rows) > 50000) throw new \LengthException('Invalid compact unit count.');
        $tracks = [];
        $records = '';
        $previous = null;
        $offset = $total = 0;
        foreach ($rows as [$id, $sequence, $object, $start, $length, $size, $iv, $mac]) {
            if ($id !== $previous) {
                if (!is_string($id) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $id)
                    || isset($tracks[$id]) || count($tracks) >= 64 || $sequence !== null
                    || ($previous !== null && $tracks[$previous][1] === null)) {
                    throw new \InvalidArgumentException('Invalid compact track.');
                }
                $tracks[$id] = [$id, null, []];
                $previous = $id;
                $group = -1;
            } else {
                if (!is_int($sequence) || $sequence < 0 || $sequence > 9007199254740991 || ($next !== null && $sequence !== $next)) {
                    throw new \InvalidArgumentException('Invalid compact sequence.');
                }
                $tracks[$id][1] ??= $sequence;
            }
            $next = $sequence === null ? null : $sequence + 1;
            if ($start === 0) {
                if ($offset !== $total) throw new \InvalidArgumentException('Incomplete compact group.');
                $tracks[$id][2][++$group] = 0;
                $offset = 0;
                $total = $size;
            }
            $nonce = base64_decode($iv, true);
            $tag = base64_decode($mac, true);
            if ($group < 0 || $object !== "$release/$id/$group.m4s" || $start !== $offset || $size !== $total
                || !is_int($size) || !is_int($length) || $length < 1 || $length > ($sequence === null ? 1048576 : 67108864)
                || $offset + $length > $size || !is_string($nonce) || strlen($nonce) !== 16 || !is_string($tag) || strlen($tag) !== 32) {
                throw new \InvalidArgumentException('Invalid compact unit.');
            }
            ++$tracks[$id][2][$group];
            $offset += $length;
            $records .= pack('V', $length).$nonce.$tag;
        }
        if ($offset !== $total || $tracks[$previous][1] === null) throw new \InvalidArgumentException('Incomplete compact track.');
        $header = json_encode([UnitProtector::PROFILE, $release, array_values($tracks), self::custom($custom)], self::JSON);
        return pack('V', strlen($header)).$header.$records;
    }
}
