<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** @internal One unit-rate media edit, optionally preceded by an empty edit. All results use track ticks. */
final class EditWindow
{
    private int $delay = 0;
    private ?int $origin = null;
    private ?int $length = null;

    public function __construct(?string $elst, int $movieScale, int $trackScale)
    {
        if ($elst === null) return;
        if (strlen($elst) < 8) throw new \UnexpectedValueException('Truncated edit list.');
        [$version, $count] = array_values(unpack('N2', $elst));
        $wide = $version === 0x1000000;
        $stride = $wide ? 20 : 12;
        if ((!$wide && $version !== 0) || !in_array($count, [1, 2], true) || strlen($elst) !== 8 + $count * $stride) {
            throw new \UnexpectedValueException('Unsupported edit list.');
        }
        for ($i = 0; $i < $count; ++$i) {
            [$duration, $time, $rate] = array_values(unpack($wide ? 'Jduration/Jtime/Nrate' : 'Nduration/Ntime/Nrate', $elst, 8 + $i * $stride));
            if (!$wide && $time >= 0x80000000) $time -= 0x100000000;
            if ($rate !== 65536 || $duration < 0 || $duration > ReleasePlan::MAX_SAFE || $time > ReleasePlan::MAX_SAFE) {
                throw new \UnexpectedValueException('Invalid edit rate or time.');
            }
            $ticks = self::convert($duration, $movieScale, $trackScale);
            if ($i < $count - 1) {
                if ($time !== -1 || !$ticks) throw new \UnexpectedValueException('Expected a leading empty edit.');
                $this->delay = $ticks;
            } else {
                if ($time < 0) throw new \UnexpectedValueException('Missing media edit.');
                $this->origin = $time;
                $this->length = $ticks ?: null;
            }
        }
    }

    /** Schema 1 players apply AAC priming themselves and have no track delay field. */
    public function checkPlaybackOrigin(bool $audio, int $firstPts): void
    {
        if ($this->delay || ($this->origin ?? 0) !== ($audio ? 0 : $firstPts)) {
            throw new \UnexpectedValueException('Unsupported playback edit or track delay.');
        }
    }

    private static function convert(int $value, int $from, int $to): int
    {
        if ($from < 1 || $to < 1 || $from > 0xffffffff || $to > 0xffffffff) {
            throw new \UnexpectedValueException('Invalid edit timescale.');
        }
        // Reduce first so even a long v1 edit never needs a floating-point intermediate.
        $a = $from;
        $b = $to;
        while ($b) [$a, $b] = [$b, $a % $b];
        $from = intdiv($from, $a);
        $to = intdiv($to, $a);
        if ($value % $from || intdiv($value, $from) > intdiv(ReleasePlan::MAX_SAFE, $to)) {
            throw new \UnexpectedValueException('Inexact or excessive edit duration.');
        }
        return intdiv($value, $from) * $to;
    }

    /** Audio priming is independent evidence for the same media origin, never an additional edit. */
    public function map(array $fragments, int $duration, ?int $priming): array
    {
        $first = $fragments[0]['presentationStartTicks'] ?? null;
        if (!is_int($first) || $first < 0 || $duration < 1 || $duration > ReleasePlan::MAX_SAFE - $this->delay
            || ($this->length !== null && $this->length !== $duration)
            || ($priming !== null && ($first !== 0 || $priming < 0))) {
            throw new \UnexpectedValueException('Invalid presentation evidence.');
        }
        $origin = $priming ?? $first;
        if ($origin > ReleasePlan::MAX_SAFE - $duration || ($this->origin !== null && $this->origin !== $origin
            && !($this->origin === 0 && $this->length === null && !$this->delay))) {
            throw new \UnexpectedValueException('Conflicting edit origin.');
        }
        $stop = $origin + $duration;
        $cursor = $first;
        $segments = [];
        foreach ($fragments as $fragment) {
            $end = $fragment['presentationEndTicks'] ?? null;
            if (($fragment['presentationStartTicks'] ?? null) !== $cursor || !is_int($end) || $end > ReleasePlan::MAX_SAFE
                || min($end, $stop) <= max($cursor, $origin)) {
                throw new \UnexpectedValueException('Discontinuous or fully trimmed fragment.');
            }
            $start = max($cursor, $origin);
            $segments[] = ['presentationStartTicks' => $this->delay + ($start - $origin), 'durationTicks' => min($end, $stop) - $start];
            $cursor = $end;
        }
        if ($cursor < $stop || ($priming === null && $cursor !== $stop)) {
            throw new \UnexpectedValueException('Unverified presentation endpoint.');
        }
        return ['segments' => $segments, 'delayTicks' => $this->delay, 'mediaOriginTicks' => $origin,
            'paddingTicks' => $cursor - $stop, 'endTicks' => $this->delay + $duration];
    }
}
