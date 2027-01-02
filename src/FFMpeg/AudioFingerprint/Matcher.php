<?php
declare(strict_types=1);

namespace FFMpeg\AudioFingerprint;

use FFMpeg\Ladder\ScanSession;

final class Matcher
{
    private const MIN_SEGMENT_ITEMS = 65;

    public function __construct(private string $command = 'ffmpeg-audio-match') {}

    public function compare(Fingerprint $a, Fingerprint $b, float $timeout = 10, ?\Closure $cancelled = null): array
    {
        return $this->matchPair($this->session($timeout, $cancelled), $a, $b);
    }

    public function search(Fingerprint $query, array $pool, int $k = 3, float $timeout = 30, ?\Closure $cancelled = null): array
    {
        if (count($pool) > 50 || $k < 1 || $k > 50) throw new \InvalidArgumentException('budget');
        $session = $this->session($timeout, $cancelled);
        $hits = [];
        foreach ($pool as $id=>$candidate) {
            $r = $this->matchPair($session, $query, $candidate);
            if ($r['count']) $hits[] = ['id'=>(string) $id] + $r;
        }
        usort($hits, static fn($a,$b) => ($b['status'] === 'whole') <=> ($a['status'] === 'whole')
            ?: $b['count'] <=> $a['count'] ?: $a['distance'] <=> $b['distance'] ?: strcmp($a['id'],$b['id']));
        return array_slice($hits, 0, $k);
    }

    private function session(float $timeout, ?\Closure $cancelled): ScanSession
    {
        if (!is_finite($timeout) || $timeout <= 0 || $timeout > 120) throw new \InvalidArgumentException('timeout');
        $session = new ScanSession($timeout, $cancelled);
        $session->tool('matcher', $this->command);
        return $session;
    }

    private function matchPair(ScanSession $session, Fingerprint $a, Fingerprint $b): array
    {
        $session->confirm();
        $left = $a->jsonSerialize();
        $right = $b->jsonSerialize();
        if ($left['tools'] !== $right['tools']) throw new \InvalidArgumentException('incompatible tools');
        $x = $left['items'];
        $y = $right['items'];
        $empty = ['count'=>0,'review'=>true,'scope'=>'audio','distance'=>null,'offset'=>null,'coverage'=>[0,0]];
        foreach ([$x,$y] as $words) {
            if (count(array_unique($words)) < max(16, count($words)/10)) {
                return ['status'=>'insufficient','reason'=>'low_diversity'] + $empty;
            }
        }
        if (min(count($x), count($y)) < self::MIN_SEGMENT_ITEMS) {
            return ['status'=>'insufficient','reason'=>'insufficient_items'] + $empty;
        }
        $out = $session->run('matcher', [], null, false, implode(',', $x)."\n".implode(',', $y)."\n");
        $rows = explode("\n", rtrim($out));
        if (array_shift($rows) !== 'f27-v1 0.3.0 0.123809524 28666') throw new \RuntimeException('matcher version');
        $best = ['status'=>'none','reason'=>'no_qualified_segment'] + $empty;
        // Keep one continuous segment. Disjoint hits cannot add up to a whole-track match.
        foreach ($rows as $row) {
            if (!preg_match('/^(\d+) (\d+) (\d+) ([0-9]+(?:\.[0-9]+)?)$/D', $row, $m)) throw new \RuntimeException('matcher output');
            $i = (int) $m[1]; $j = (int) $m[2]; $n = (int) $m[3]; $distance = (float) $m[4];
            if (!$n || $i+$n > count($x) || $j+$n > count($y) || $distance > 32) throw new \RuntimeException('segment bounds');
            if ($distance > 7 || $n < self::MIN_SEGMENT_ITEMS || $n < $best['count'] || ($n === $best['count'] && $distance >= $best['distance'])) continue;
            $coverage = [$n/count($x), $n/count($y)];
            $whole = !$left['window'] && !$right['window'] && min($coverage) >= 0.8;
            $startA = $left['start']+$i*Fingerprint::STEP;
            $startB = $right['start']+$j*Fingerprint::STEP;
            $span = $n*Fingerprint::STEP;
            $best = ['status'=>$whole ? 'whole' : 'local','reason'=>'continuous_segment','scope'=>'audio','review'=>true,
                'count'=>$n,'distance'=>$distance,'coverage'=>$coverage,'offset'=>($startB-$startA)/Fingerprint::RATE,
                'ranges'=>[[$startA,$startA+$span],[$startB,$startB+$span]]];
        }
        $session->confirm();
        return $best;
    }
}
