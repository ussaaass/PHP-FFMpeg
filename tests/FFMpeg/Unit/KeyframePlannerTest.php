<?php
declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\Scene\KeyframePlanner;
use PHPUnit\Framework\TestCase;

final class KeyframePlannerTest extends TestCase
{
    private KeyframePlanner $planner;

    protected function setUp(): void
    {
        $this->planner = new KeyframePlanner();
    }

    private function checkCoverage(array $plan): void
    {
        $n = $plan['totalFrames'];
        $q = $plan['frameRate']['denominator'];
        $limits = $plan['limits'];
        $at = $ticks = 0;
        $starts = [];
        foreach ($plan['segments'] as $segment) {
            $length = $segment['end'] - $at;
            self::assertTrue($length >= min($n, $limits['min']) && $length <= $limits['max']);
            self::assertSame([$at, $length, $ticks, $segment['end'] * $q, $length * $q], [
                $segment['start'], $segment['frames'], $segment['startTicks'], $segment['endTicks'], $segment['durationTicks'],
            ]);
            $starts[] = $at;
            $ticks += $segment['durationTicks'];
            $at = $segment['end'];
        }
        self::assertSame($n, $at);
        self::assertSame($n * $q, $ticks);
        self::assertSame($starts, $plan['keyframes']);
        self::assertSame([...$starts, $n], array_column($plan['boundaries'], 'frame'));
        self::assertSame(array_map(static fn($i)=>$i * $q, [...$starts, $n]), array_column($plan['boundaries'], 'ticks'));
        self::assertSame(count($starts), $plan['summary']['segmentCount']);
        self::assertSame($ticks, $plan['summary']['durationTicks']);
    }

    public function testThreeRates(): void
    {
        foreach ([
            [25, 1, [50,100,150], [0,120,201,251], [201,80,120]],
            [24000, 1001, [48,96,143], [0,78,166,240], [78,166]],
            [30000, 1001, [60,120,179], [0,70,215,300], [215,70,70]],
        ] as [$p,$q,$limits,$cuts,$events]) {
            $plan = $this->planner->plan(end($cuts), $p, $q, $events);
            self::assertSame($limits, array_values($plan['limits']));
            self::assertSame(['numerator'=>1, 'denominator'=>$p], $plan['timeBase']);
            self::assertSame($cuts, array_column($plan['boundaries'], 'frame'));
            $this->checkCoverage($plan);
        }
    }

    public function testNoScenesAndTailTie(): void
    {
        $plan = $this->planner->plan(201, 25, 1);
        self::assertSame([0,101], $plan['keyframes']);
        self::assertSame([101], $plan['added']);
        self::assertSame(['start','regular','end'], array_column($plan['boundaries'],'reason'));
        self::assertSame([], $plan['adopted']);
        $this->checkCoverage($plan);
    }

    public function testRecordedBurst(): void
    {
        // F19 burst/study.json: scan.events and the recorded globally optimal schedule.
        $events = [8,16,24,32,41,58,67,89,100,112,120,135,142,159,184,211,239,263,285];
        $plan = $this->planner->plan(300, 25, 1, $events);
        self::assertSame([0,100,211,300], array_column($plan['boundaries'],'frame'));
        self::assertSame([100,211], $plan['adopted']);
        self::assertSame([8,16,24,32,41,58,67,89,112,120,135,142,159,184,239,263,285], $plan['discarded']);
        self::assertSame([], $plan['added']);
        $this->checkCoverage($plan);
    }

    public function testNormalizationAndRepeatability(): void
    {
        $raw = [215,70,70,1];
        $plan = $this->planner->plan(300, 30000, 1001, $raw);
        self::assertSame($raw, $plan['provided']);
        self::assertSame([1,70,215], $plan['candidates']);
        self::assertSame([70,215], $plan['adopted']);
        self::assertSame([1], $plan['discarded']);
        self::assertSame(['start','scene','scene','end'], array_column($plan['boundaries'],'reason'));
        self::assertSame($plan, $this->planner->plan(300, 30000, 1001, $raw));
        $plan['provided'] = $plan['candidates'];
        self::assertSame($plan, $this->planner->plan(300, 30000, 1001, [1,70,215]));
    }

    private function rejects(string $reason, callable $call): void
    {
        try { $call(); self::fail('Expected '.$reason); }
        catch (\InvalidArgumentException | \LengthException | \RuntimeException $error) {
            self::assertSame($reason, $error->getMessage());
        }
    }

    public function testInvalidFrames(): void
    {
        foreach ([-1,0,100,101,1.5,'1',true,null,[]] as $i) {
            $this->rejects('sceneFrame', fn()=>$this->planner->plan(100,25,1,[$i]));
        }
        foreach ([0,-1,108001,100.0,'100',false,null] as $n) {
            $this->rejects('totalFrames', fn()=>$this->planner->plan($n,25,1));
        }
    }

    public function testInvalidRates(): void
    {
        foreach ([[25,0],[25,-1],[-25,1],[0,1],[24,1],[50,2],[23.976,1],[29.97,1],['25',1],[25,1.0]] as [$p,$q]) {
            $this->rejects('fps', fn()=>$this->planner->plan(100,$p,$q));
        }
    }

    public function testShortException(): void
    {
        foreach ([1,49,50] as $n) {
            $plan = $this->planner->plan($n,25,1);
            self::assertSame($n < 50, $plan['summary']['short']);
            self::assertSame($n < 50 ? 'short' : 'end', $plan['boundaries'][1]['reason']);
            self::assertSame([0], $plan['keyframes']);
            $this->checkCoverage($plan);
        }
    }

    public function testDenseAndLongShots(): void
    {
        $dense = $this->planner->plan(5000,25,1,range(1,4096));
        $this->checkCoverage($dense);
        self::assertNotEmpty($dense['adopted']);
        self::assertNotEmpty($dense['added']);
        self::assertSame(4096, count($dense['adopted']) + count($dense['discarded']));
        self::assertSame([], array_intersect($dense['added'], $dense['candidates']));
        self::assertSame([0,100,200,300,400], $this->planner->plan(500,25,1)['keyframes']);
    }

    public function testLongRationalTimeline(): void
    {
        $plan = $this->planner->plan(108000,30000,1001);
        self::assertSame(108108000, $plan['summary']['durationTicks']);
        self::assertSame(900, $plan['summary']['segmentCount']);
        $this->checkCoverage($plan);
    }

    public function testBudgetsAndCancellation(): void
    {
        $this->rejects('candidates', fn()=>$this->planner->plan(100,25,1,array_fill(0,4097,1)));
        $this->rejects('cancelled', fn()=>$this->planner->plan(1,25,1,[],static fn()=>true));
        $calls = 0;
        $stop = static function () use (&$calls) { return ++$calls === 2; };
        $this->rejects('cancelled', fn()=>$this->planner->plan(108000,25,1,[],$stop));
        self::assertSame(2,$calls);

        // Exercise the post-optimization guard without exposing adjustable limits in the API.
        $backtrack = new \ReflectionMethod(KeyframePlanner::class, 'backtrack');
        if (PHP_VERSION_ID < 80100) $backtrack->setAccessible(true);
        $prev = [];
        for ($i=50; $i<=90050; $i+=50) $prev[$i] = $i-50;
        self::assertCount(1801, $backtrack->invoke($this->planner, $prev, 90000));
        $this->rejects('segments', fn()=>$backtrack->invoke($this->planner, $prev, 90050));
    }

    public function testAgainstExhaustivePartitions(): void
    {
        // Enumerate complete legal paths. Lexicographic reversed lengths break equal-cost ties.
        foreach ([[151,[51,97]], [201,[]], [201,[53,92,131,150]]] as [$n,$events]) {
            $best = null;
            $walk = function (int $at, array $path, string $tie, int $cost) use (&$walk,&$best,$n,$events) {
                if ($at === $n) {
                    $option = [$cost, $tie, $path];
                    if ($best === null || $option < $best) $best = $option;
                    return;
                }
                for ($length=50; $length<=150 && $at+$length<=$n; ++$length) {
                    $end = $at + $length;
                    if ($end !== $n && $n-$end < 50) continue;
                    $score = abs(100-$length) + (in_array($end,$events,true) ? -45 : 20);
                    $walk($end, [...$path,$end], chr($length).$tie, $cost+$score);
                }
            };
            $walk(0,[0],'',0);
            self::assertSame($best[2], array_column($this->planner->plan($n,25,1,$events)['boundaries'],'frame'));
        }
    }
}
