<?php
declare(strict_types=1);

namespace FFMpeg\Scene;

/** Advisory boundaries for renditions sharing a zero-based CFR timeline. */
final class KeyframePlanner
{
    private const MAX_FRAMES = 108000;
    private const MAX_CANDIDATES = 4096;
    private const MAX_SEGMENTS = 1800;

    /**
     * Validate scalar types explicitly, including calls from weakly typed PHP.
     * @param int $totalFrames Exclusive end frame
     * @param int $fpsNumerator
     * @param int $fpsDenominator
     * @param int[] $sceneFrames Preferred interior boundaries, in any order
     * @param null|callable():bool $cancelled
     */
    public function plan(
        mixed $totalFrames,
        mixed $fpsNumerator,
        mixed $fpsDenominator,
        array $sceneFrames = [],
        ?callable $cancelled = null
    ): array {
        if (!is_int($totalFrames) || $totalFrames < 1 || $totalFrames > self::MAX_FRAMES) {
            throw new \InvalidArgumentException('totalFrames');
        }
        $p = $fpsNumerator;
        $q = $fpsDenominator;
        if (!in_array([$p, $q], [[25, 1], [24000, 1001], [30000, 1001]], true)) {
            throw new \InvalidArgumentException('fps');
        }
        if (count($sceneFrames) > self::MAX_CANDIDATES) {
            throw new \LengthException('candidates');
        }

        $provided = $hits = [];
        foreach ($sceneFrames as $frame) {
            if (!is_int($frame) || $frame <= 0 || $frame >= $totalFrames) {
                throw new \InvalidArgumentException('sceneFrame');
            }
            $provided[] = $frame;
            $hits[$frame] = true;
        }
        ksort($hits, SORT_NUMERIC);
        $candidates = array_keys($hits);
        $min = intdiv(2 * $p + $q - 1, $q);
        $target = intdiv(8 * $p + $q, 2 * $q);
        $max = intdiv(6 * $p, $q);
        self::check($cancelled);
        $cuts = $this->optimal($totalFrames, $min, $target, $max, $hits, $cancelled);

        $boundaries = [['frame'=>0, 'ticks'=>0, 'reason'=>'start']];
        $segments = $adopted = $added = [];
        $short = $totalFrames < $min;
        $start = 0;
        foreach (array_slice($cuts, 1) as $end) {
            $length = $end - $start;
            if ($end === $totalFrames) {
                $reason = $short ? 'short' : 'end';
            } elseif (isset($hits[$end])) {
                $reason = 'scene';
                $adopted[] = $end;
            } else {
                $reason = 'regular';
                $added[] = $end;
            }
            $boundaries[] = ['frame'=>$end, 'ticks'=>$end * $q, 'reason'=>$reason];
            $segments[] = [
                'start'=>$start, 'end'=>$end, 'frames'=>$length,
                'startTicks'=>$start * $q, 'endTicks'=>$end * $q, 'durationTicks'=>$length * $q,
            ];
            $start = $end;
        }
        self::check($cancelled);
        return [
            'totalFrames'=>$totalFrames,
            'frameRate'=>['numerator'=>$p, 'denominator'=>$q],
            'timeBase'=>['numerator'=>1, 'denominator'=>$p],
            'limits'=>compact('min', 'target', 'max'),
            'provided'=>$provided, 'candidates'=>$candidates, 'adopted'=>$adopted,
            'discarded'=>array_values(array_diff($candidates, $adopted)), 'added'=>$added,
            'keyframes'=>array_slice($cuts, 0, -1), 'boundaries'=>$boundaries, 'segments'=>$segments,
            'summary'=>['segmentCount'=>count($segments), 'durationTicks'=>$totalFrames * $q, 'short'=>$short],
        ];
    }

    private static function check(?callable $cancelled): void
    {
        if ($cancelled !== null && $cancelled()) {
            throw new \RuntimeException('cancelled');
        }
    }

    private function optimal(int $n, int $min, int $target, int $max, array $hits, ?callable $cancelled): array
    {
        if ($n < $min) return [0, $n];
        if (intdiv($n + $max - 1, $max) > intdiv($n, $min)) {
            throw new \InvalidArgumentException('infeasible');
        }
        $cost = [0];
        $previous = [0];
        for ($end = 1; $end <= $n; ++$end) {
            if ($end % 512 === 0) self::check($cancelled);
            $best = PHP_INT_MAX;
            $from = -1;
            $first = max(0, $end - $max);
            // Shortest last segment first. Strict improvement preserves this tie-break recursively.
            for ($start = $end - $min; $start >= $first; --$start) {
                if ($cost[$start] === null) continue;
                $value = $cost[$start] + abs($end - $start - $target);
                if ($value < $best) {
                    $best = $value;
                    $from = $start;
                }
            }
            $previous[] = $from;
            $cost[] = $from < 0 ? null : $best + 20 - (isset($hits[$end]) ? 65 : 0);
        }
        return $this->backtrack($previous, $n);
    }

    private function backtrack(array $previous, int $end): array
    {
        $cuts = [$end];
        while ($end > 0) {
            if (count($cuts) > self::MAX_SEGMENTS) throw new \LengthException('segments');
            $end = $previous[$end];
            $cuts[] = $end;
        }
        return array_reverse($cuts);
    }
}
