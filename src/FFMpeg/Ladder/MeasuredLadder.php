<?php
declare(strict_types=1);

namespace FFMpeg\Ladder;

/** Experimental replay of a trusted, independently pinned measurement report. */
final class MeasuredLadder
{
    private const POLICY = '9c749a5ceacc5852a7c1479ee4e25459d4be4fb692349992c68627975bb75472';
    private const FIXED = [240=>350000, 360=>700000, 720=>2500000];
    private const FLOOR = [240=>['same'=>.93,'display'=>.70], 360=>['same'=>.94,'display'=>.78], 720=>['same'=>.95,'display'=>.95]];
    private const SECOND = 25000000;

    public function evaluate(array $analysis, string $measurements, string $trustedSha256): array
    {
        $result = ['experimental'=>true, 'requiresReview'=>true, 'productionAuthorized'=>false,
            'baselineBps'=>self::FIXED, 'candidateBps'=>null, 'evidenceComplete'=>false, 'reason'=>null];
        try {
            self::requireEvidence(($analysis['complete'] ?? null) === true && ($analysis['video']['durationSeconds'] ?? null) === 10
                && ($analysis['analyzedFrames'] ?? null) === 250, 'analysis');
            self::requireEvidence($measurements !== '' && strlen($measurements) <= 1048576, 'evidence.size');
            self::requireEvidence(hash_equals($trustedSha256,hash('sha256',$measurements)), 'evidence.digest');
            $r = json_decode($measurements,true,32,JSON_THROW_ON_ERROR);
            self::requireEvidence(($r['schema'] ?? null) === 2 && ($r['policy'] ?? null) === self::POLICY
                && ($r['seconds'] ?? null) === 10 && ($r['streams'] ?? null) === [0,1]
                && preg_match('/^[a-f0-9]{64}$/D',$r['sha256'] ?? '') && $r['sha256'] === ($analysis['sha256'] ?? null), 'source');
            foreach (['ffmpeg','ffprobe'] as $name) {
                self::requireEvidence((bool)preg_match('/^[a-f0-9]{64}$/D',$r['tools'][$name] ?? ''), 'source');
            }
            $features = $r['features'] ?? [];
            self::requireEvidence(is_array($features) && array_keys($features) === range(0,9), 'features');
            foreach ($features as $score) self::requireEvidence(is_int($score) && $score >= 0, 'features');
            $sampling = GrayScan::sampling($features);
            $windows = array_column($sampling['windows'],'startSecond');
            self::requireEvidence($windows === ($r['trial']['windows'] ?? null)
                && $windows === array_column($analysis['sampling']['windows'] ?? [],'startSecond'), 'windows');
            $grid = $r['trial']['grid'] ?? [];
            self::requireEvidence(array_keys($grid) === [240,360,720], 'grid');
            $points = [];
            $baselineFailed = false;
            foreach (self::FIXED as $h=>$rate) {
                self::requireEvidence(array_keys($grid[$h]) === [60,80,100], 'grid');
                foreach ($grid[$h] as $percent=>$point) {
                    $row = $this->compare($h, $point, $grid[$h][100], intdiv($rate*$percent,100), $windows);
                    self::requireEvidence($row['reasons'] === ($point['reasons'] ?? null), 'conflict');
                    $points[$h][$percent] = $row;
                }
                if ($points[$h][100]['reasons']) $baselineFailed = true;
            }
            $best = $this->choose($points);
            self::requireEvidence(($best !== null) === ($r['trial']['feasible'] ?? null)
                && ($best[1] ?? self::FIXED) === ($r['trial']['rates'] ?? null), 'conflict');

            // A sampled solution may already have failed on the recorded whole title.
            $full = [];
            $failed = [];
            foreach (['B0'=>'baseline','B2'=>'comparison'] as $id=>$label) {
                $product = $r['products'][$id] ?? [];
                self::requireEvidence(is_array($product['reasons'] ?? null), 'coverage');
                $failed[$label] = !empty($product['reasons']);
                foreach (self::FIXED as $h=>$rate) {
                    $full[$label][$h] = $this->compare($h, $product['levels'][$h] ?? [], $r['products']['B0']['levels'][$h] ?? [],
                        $id === 'B0' ? $rate : ($best[1][$h] ?? $rate), range(0,9));
                    if ($full[$label][$h]['reasons']) $failed[$label] = true;
                }
            }
            $result += ['sha256'=>$r['sha256'], 'measurementSha256'=>$trustedSha256, 'measurementTools'=>$r['tools'],
                'metric'=>'SSIM All', 'sampleSeconds'=>$windows, 'sampleFrames'=>100,
                'unsampledFrames'=>$sampling['uncoveredFrames'], 'measuredPoints'=>$points,
                'sampleFeasible'=>$best !== null, 'samplePacketBytes'=>$best[0] ?? null,
                'wholeTitleChecks'=>$full, 'wholeTitleFrames'=>250];
            $result['evidenceComplete'] = true;
            if ($baselineFailed || $failed['baseline']) $result['reason'] = 'baseline';
            elseif (!$best) $result['reason'] = 'no_solution';
            elseif ($failed['comparison'] || ($r['state'] ?? null) !== 'insufficient_evidence'
                || ($r['reason'] ?? null) !== 'uncalibrated') $result['reason'] = 'whole_title';
            else $result['candidateBps'] = $best[1];
        } catch (\UnexpectedValueException $e) {
            $result['reason'] = $e->getMessage();
        } catch (\JsonException | \TypeError $e) {
            $result['reason'] = 'invalid';
        }
        return $result;
    }

    private static function requireEvidence(bool $ok, string $reason): void
    {
        if (!$ok) throw new \UnexpectedValueException($reason);
    }

    private function compare(int $height, array $point, array $base, int $rate, array $windows): array
    {
        $bytes = $point['bytes'] ?? null;
        self::requireEvidence(($point['rate'] ?? null) === $rate && is_int($bytes) && $bytes > 0 && $bytes <= 1073741824
            && self::number($point['packetBps'] ?? null) === (float)(8*$bytes/count($windows)), 'point');
        $quality = $reasons = [];
        foreach (self::FLOOR[$height] as $key=>$floor) {
            $a = $this->metric($point[$key] ?? [], $floor, count($windows));
            $b = $this->metric($base[$key] ?? [], $floor, count($windows));
            $loss = array_map(static fn($x,$y)=>$x-$y, $b['ticks'], $a['ticks']);
            $p5Loss = $b['p5']-$a['p5'];
            if ($a['low']) $reasons[] = $key.'.floor';
            if (array_sum($loss) > 125000*count($windows)) $reasons[] = $key.'.mean';
            if ($p5Loss > 250000) $reasons[] = $key.'.p5';
            if (max($loss) > 500000) $reasons[] = $key.'.local';
            $quality[$key] = ['mean'=>$point[$key]['mean'], 'p5'=>$point[$key]['p5'], 'floor'=>$floor,
                'seconds'=>$point[$key]['segments'], 'minimum'=>min($a['ticks'])/self::SECOND,
                'meanLoss'=>array_sum($loss)/(count($windows)*self::SECOND),
                'p5Loss'=>$p5Loss/self::SECOND, 'secondLoss'=>array_map(static fn($v)=>$v/self::SECOND,$loss)];
        }
        return compact('rate','bytes','quality','reasons');
    }

    private static function number(mixed $value): float
    {
        self::requireEvidence((is_int($value) || is_float($value)) && is_finite($value), 'metric');
        return (float)$value;
    }

    private function metric(array $row, float $floor, int $n): array
    {
        $segments = $row['segments'] ?? [];
        self::requireEvidence(array_keys($segments) === range(0,$n-1) && ($row['frames'] ?? null) === 25*$n, 'coverage');
        $ticks = [];
        $low = 0;
        foreach ($segments as $segment) {
            $v = self::number($segment);
            $t = (int)round($v*self::SECOND);
            self::requireEvidence(abs($v) <= 1 && abs($t/self::SECOND-$v) < 1e-12, 'metric');
            $ticks[] = $t;
            if ($t < (int)round($floor*self::SECOND)) ++$low;
        }
        $sorted = $ticks;
        sort($sorted);
        $p5 = $sorted[intdiv(5*$n+99,100)-1];
        self::requireEvidence(($row['low'] ?? null) === $low && self::number($row['p5'] ?? null) === (float)($p5/self::SECOND)
            && self::number($row['mean'] ?? null) === (float)(array_sum($ticks)/($n*self::SECOND)), 'conflict');
        return compact('ticks','low','p5');
    }

    private function choose(array $points): ?array
    {
        $best = null;
        foreach ($points[240] as $a) foreach ($points[360] as $b) foreach ($points[720] as $c) {
            if ($a['reasons'] || $b['reasons'] || $c['reasons'] || $a['bytes'] >= $b['bytes'] || $b['bytes'] >= $c['bytes']) continue;
            $cost = [$a['bytes']+$b['bytes']+$c['bytes'], [240=>$a['rate'],360=>$b['rate'],720=>$c['rate']]];
            if ($best === null || $cost < $best) $best = $cost;
        }
        return $best;
    }
}
