<?php
declare(strict_types=1);

namespace FFMpeg\Ladder;

/** @internal Streaming 32 x 18 gray frames, in presentation order. */
final class GrayScan
{
    private string $buffer = '';
    private ?string $previous = null;
    private int $frames = 0;
    private array $seconds = [];

    public function __construct(private int $expected) {}

    public function push(string $chunk): void
    {
        $data = $this->buffer.$chunk;
        for ($offset = 0; $offset + 576 <= strlen($data); $offset += 576) {
            if ($this->frames >= $this->expected) throw new \RuntimeException('scan.count');
            $frame = substr($data, $offset, 576);
            $spatial = $temporal = $dark = 0;
            for ($x = 0; $x < 576; ++$x) {
                $y = ord($frame[$x]);
                if ($x % 32) $spatial += abs($y - ord($frame[$x-1]));
                if ($this->previous !== null) $temporal += abs($y - ord($this->previous[$x]));
                $dark += max(0, 48 - $y);
            }
            $this->previous = $frame;
            $s = intdiv($this->frames++, 25);
            $this->seconds[$s] ??= ['startFrame'=>$s*25, 'endFrame'=>($s+1)*25,
                'spatial'=>0, 'temporal'=>0, 'dark'=>0, 'score'=>0];
            $this->seconds[$s]['spatial'] += $spatial;
            $this->seconds[$s]['temporal'] += $temporal;
            $this->seconds[$s]['dark'] += $dark;
            $this->seconds[$s]['score'] += $spatial + $temporal + $dark;
        }
        $this->buffer = substr($data, $offset);
    }

    public function frames(): int { return $this->frames; }

    public function finish(): array
    {
        if ($this->buffer !== '' || $this->frames !== $this->expected || !$this->frames || $this->frames % 25) {
            throw new \RuntimeException('scan.count');
        }
        return $this->seconds;
    }

    public static function sampling(array $scores): array
    {
        $n = count($scores);
        if (!$n || $n > 600 || array_keys($scores) !== range(0, $n-1)) throw new \InvalidArgumentException('scores');
        $anchors = $n > 60 ? 29 : 3;
        $selected = [];
        for ($i = 0; $i < $anchors; ++$i) {
            $s = min($n-1, intdiv($i*$n, $anchors-1));
            $selected[$s][] = match ($i) {
                0 => 'start', $anchors-1 => 'end', intdiv($anchors,2) => 'middle', default => 'uniform',
            };
        }
        $rest = array_diff_key($scores, $selected);
        if ($rest) $selected[array_search(max($rest), $rest, true)] = ['highestRemaining'];
        ksort($selected);
        $windows = $gaps = [];
        $next = 0;
        foreach ($selected as $s=>$reasons) {
            if ($next < $s*25) $gaps[] = [$next, $s*25];
            $next = ($s+1)*25;
            $windows[] = ['startFrame'=>$s*25, 'endFrame'=>$next, 'startSecond'=>$s,
                'endSecond'=>$s+1, 'score'=>$scores[$s], 'reasons'=>$reasons];
        }
        return ['windows'=>$windows, 'coveredFrames'=>count($windows)*25, 'fraction'=>[count($windows),$n],
            'uncoveredFrames'=>$gaps, 'complete'=>!$gaps, 'qualityMeasured'=>false];
    }
}
