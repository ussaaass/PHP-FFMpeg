<?php
declare(strict_types=1);

namespace FFMpeg\Episodes;

use FFMpeg\AudioFingerprint\{Fingerprint, Generator, Matcher};

final class AudioSegments
{
    private const TYPES = ['intro', 'credits'];
    private const MIN_SPAN = 15 * Fingerprint::RATE;

    public function __construct(private Generator $generator, private Matcher $matcher) {}

    private static function deadline(float $seconds, ?\Closure $cancel): \Closure
    {
        if (!is_finite($seconds) || $seconds <= 0 || $seconds > 600) throw new \InvalidArgumentException('budget');
        $end = hrtime(true) + $seconds * 1e9;
        return static function () use ($end, $cancel): float {
            if ($cancel && $cancel()) throw new \RuntimeException('cancelled');
            $left = ($end - hrtime(true)) / 1e9;
            if ($left <= 0) throw new \RuntimeException('timeout');
            return $left;
        };
    }

    private static function span($range, int $limit): bool
    {
        return is_array($range) && count($range) === 2 && is_int($range[0] ?? null) && is_int($range[1] ?? null)
            && $range[0] >= 0 && $range[0] < $range[1] && $range[1] <= $limit;
    }

    private static function validate(array $rows): void
    {
        if (!$rows || count($rows) > 12 || array_keys($rows) !== range(0, count($rows)-1)) throw new \InvalidArgumentException('episodes');
        $seen = [];
        foreach ($rows as $row) {
            foreach (['group','id','version'] as $key) {
                if (!is_string($row[$key] ?? null) || trim($row[$key]) === '' || strlen($row[$key]) > 128) throw new \InvalidArgumentException($key);
            }
            if ($row['group'] !== $rows[0]['group'] || isset($seen[$row['id']])) throw new \InvalidArgumentException('mixed group or duplicate episode');
            $seen[$row['id']] = true;
            if (!is_int($row['track'] ?? null) || $row['track'] < 0) throw new \InvalidArgumentException('track');
            foreach (self::TYPES as $type) {
                if (!self::span($row[$type] ?? null, Fingerprint::MAX_SECONDS)) throw new \InvalidArgumentException('window');
                $length = $row[$type][1] - $row[$type][0];
                if ($length < 10 || $length > 300) throw new \InvalidArgumentException('length');
                foreach (['manual','chapter'] as $source) {
                    if (isset($row[$source][$type]) && !self::span($row[$source][$type], Fingerprint::MAX_SECONDS*Fingerprint::RATE)) {
                        throw new \InvalidArgumentException('mark');
                    }
                }
            }
            foreach (['manual','chapter'] as $source) {
                if (array_key_exists($source,$row) && (!is_array($row[$source]) || array_diff(array_keys($row[$source]),self::TYPES))) {
                    throw new \InvalidArgumentException('marks');
                }
            }
            if ($row['intro'][1] > $row['credits'][0]) throw new \InvalidArgumentException('overlap');
        }
    }

    /** Convert one caller-approved FFprobe chapter from a zero-origin timeline. */
    public static function chapter(array $chapter): array
    {
        $range = [];
        foreach (['start_time','end_time'] as $key) {
            if (!is_numeric($chapter[$key] ?? null) || !is_finite((float)$chapter[$key]) || $chapter[$key] < 0
                || $chapter[$key] > Fingerprint::MAX_SECONDS) throw new \InvalidArgumentException('chapter');
            $range[] = (int)round($chapter[$key]*Fingerprint::RATE);
        }
        if (!self::span($range, Fingerprint::MAX_SECONDS*Fingerprint::RATE)) throw new \InvalidArgumentException('chapter');
        return $range;
    }

    /** One extraction per window. Persist the returned rows as trusted JSON. */
    public function prepare(array $episodes, float $timeout = 300, ?\Closure $cancel = null, ?array &$cost = null): array
    {
        $left = self::deadline($timeout, $cancel);
        self::validate($episodes);
        $result = $cost = $paths = [];
        foreach ($episodes as $row) {
            $path = $row['path'] ?? null;
            if (!is_string($path) || realpath($path) !== $path || !is_file($path) || isset($paths[$path])) throw new \InvalidArgumentException('media');
            $paths[$path] = true;
        }
        foreach ($episodes as $row) {
            foreach (self::TYPES as $type) {
                [$start,$end] = $row[$type];
                $fp = $this->generator->window($row['path'], $row['track'], $start, $end-$start, min(60,$left()), $cancel, $stats);
                $row['prints'][$type] = json_encode($fp, JSON_THROW_ON_ERROR);
                $cost[] = ['episode'=>$row['id'],'type'=>$type,'bytes'=>strlen($row['prints'][$type])] + $stats;
            }
            unset($row['path']);
            $result[] = $row;
        }
        $left();
        return $result;
    }

    /** Compare each unordered pair once per type, without opening any media. */
    public function suggest(array $rows, float $timeout = 60, ?\Closure $cancel = null): array
    {
        $left = self::deadline($timeout, $cancel);
        self::validate($rows);
        $prints = $evidence = $segments = [];
        foreach ($rows as $i=>$row) {
            $identity = null;
            foreach (self::TYPES as $type) {
                $fp = Fingerprint::fromJson($row['prints'][$type] ?? '');
                $d = $fp->jsonSerialize();
                $expected = array_map(static fn($v)=>$v*Fingerprint::RATE, $row[$type]);
                $actual = [$d['stream'],$d['declared'],$d['tools'],$d['timeline']['containerUs'] ?? null];
                if (!$d['window'] || !isset($d['timeline']) || $d['track'] !== $row['track'] || [$d['start'],$d['end']] !== $expected
                    || ($identity !== null && $actual !== $identity)) throw new \InvalidArgumentException('window identity');
                $identity = $actual;
                foreach (['manual','chapter'] as $source) {
                    if (($row[$source][$type][1] ?? 0) > $d['declared']) throw new \InvalidArgumentException('mark outside track');
                }
                $prints[$type][$i] = $fp;
            }
        }
        foreach ($prints as $type=>$set) {
            $edges = [];
            foreach ($set as $i=>$a) {
                for ($j=$i+1; $j<count($set); ++$j) {
                    $match = $this->matcher->compare($a, $set[$j], min(10,$left()), $cancel);
                    $evidence[] = ['type'=>$type,'left'=>$rows[$i]['id'],'right'=>$rows[$j]['id']] + $match;
                    $edges[$i][$j] = $match;
                    if (isset($match['ranges'])) {
                        $match['ranges'] = array_reverse($match['ranges']);
                        $match['offset'] = -$match['offset'];
                    }
                    $edges[$j][$i] = $match;
                }
            }
            foreach ($rows as $i=>$row) {
                $d = $set[$i]->jsonSerialize();
                $indices[$i][$type] = count($segments);
                $segments[] = ['group'=>$row['group'],'episode'=>$row['id'],'version'=>$row['version'],
                    'track'=>$d['track'],'stream'=>$d['stream'],'type'=>$type,'unit'=>'sample','rate'=>Fingerprint::RATE,
                    'origin'=>'audio_start','window'=>[$d['start'],$d['end']],'review'=>true]
                    + self::resolve($row, $type, self::consensus($rows,$edges,$i));
            }
        }
        foreach ($indices as ['intro'=>$intro, 'credits'=>$credits]) {
            $head = $segments[$intro]['suggested'];
            $tail = $segments[$credits]['suggested'];
            if ($head === null || $tail === null || $head[1] <= $tail[0]) continue;
            foreach ([$intro, $credits] as $index) {
                $segments[$index]['status'] = 'conflict';
                $segments[$index]['conflicts'][] = 'intro_credits_order';
                $segments[$index]['suggested'] = null;
            }
        }
        $left();
        return ['segments'=>$segments,'evidence'=>$evidence];
    }

    private static function overlap(array $a, array $b): int
    {
        return min($a[1],$b[1])-max($a[0],$b[0]);
    }

    private static function consensus(array $rows, array $edges, int $i): array
    {
        $peers = $edges[$i] ?? [];
        $support = [];
        $reason = 'too_few_episodes';
        $comparable = $hits = 0;
        foreach ($peers as $j=>$a) {
            if ($a['status'] === 'insufficient') {
                if ($reason !== 'low_diversity') $reason = $a['reason'];
                continue;
            }
            ++$comparable;
            if (!isset($a['ranges'])) continue;
            ++$hits;
            // Require a closed triangle with the same span on all three timelines.
            foreach ($peers as $k=>$b) {
                if ($k <= $j || !isset($b['ranges'],$edges[$j][$k]['ranges'])) continue;
                $c = $edges[$j][$k];
                if (abs($a['offset']+$c['offset']-$b['offset']) > 0.5) continue;
                if (min(self::overlap($a['ranges'][0],$b['ranges'][0]), self::overlap($a['ranges'][1],$c['ranges'][0]),
                    self::overlap($b['ranges'][1],$c['ranges'][1])) < self::MIN_SPAN) continue;
                $support[$j] = $a['ranges'][0];
                $support[$k] = $b['ranges'][0];
            }
        }
        $ids = array_map(static fn($j)=>$rows[$j]['id'], array_keys($support));
        $base = ['supportingEpisodes'=>$ids,'independentCount'=>$ids ? count($ids)+1 : 0];
        if (!$support) {
            if ($comparable >= 2) $reason = $hits ? 'insufficient_consensus' : 'no_common_span';
            elseif ($comparable === 1) {
                $reason = count($rows) < 3 ? 'too_few_episodes' : ($hits ? 'insufficient_consensus' : 'too_few_comparable_episodes');
            }
            return $base + ['reason'=>$reason,'features'=>null,'audioCandidate'=>null];
        }
        $start = max(array_column($support,0));
        $end = min(array_column($support,1));
        if ($end-$start < self::MIN_SPAN) return $base + ['reason'=>'competing_spans','features'=>null,'audioCandidate'=>null];
        // Inset the uncertain feature edges; never extend to the end of the file.
        return $base + ['reason'=>'recurring_audio','features'=>[$start,$end],
            'audioCandidate'=>[$start+2*Fingerprint::RATE,$end-intdiv(Fingerprint::RATE,2)]];
    }

    private static function resolve(array $row, string $type, array $audio): array
    {
        $manual = $row['manual'][$type] ?? null;
        $chapter = $row['chapter'][$type] ?? null;
        $trusted = $manual ?? $chapter;
        $candidate = $audio['audioCandidate'];
        $conflicts = [];
        if ($manual && $chapter && $manual !== $chapter) $conflicts[] = 'manual_vs_chapter';
        if ($trusted && $candidate && ($candidate[0] < $trusted[0] || $candidate[1] > $trusted[1])) $conflicts[] = 'mark_vs_audio';
        if ($audio['reason'] === 'competing_spans') $conflicts[] = 'competing_spans';
        $source = $manual ? 'manual' : ($chapter ? 'chapter' : ($candidate ? 'audio' : null));
        $status = $source ? 'candidate' : ($audio['reason'] === 'no_common_span' ? 'none' : 'insufficient');
        return $audio + ['manual'=>$manual,'chapter'=>$chapter,'source'=>$source,'conflicts'=>$conflicts,
            'status'=>$conflicts ? 'conflict' : $status,'suggested'=>$conflicts ? null : ($trusted ?? $candidate)];
    }
}
