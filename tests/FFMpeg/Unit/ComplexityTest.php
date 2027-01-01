<?php
declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\Ladder\{GrayScan, MeasuredLadder};
use PHPUnit\Framework\TestCase;

final class ComplexityTest extends TestCase
{
    public function testGrayComponentsAndCrossSecondDifference(): void
    {
        $scan = new GrayScan(50);
        $data = str_repeat(str_repeat(chr(0).chr(48),288),25).str_repeat(chr(48),576*25);
        foreach (str_split($data,731) as $chunk) $scan->push($chunk);
        [$first,$last] = $scan->finish();
        self::assertSame(31*18*48*25,$first['spatial']);
        self::assertSame(288*48*25,$first['dark']);
        self::assertSame(0,$first['temporal']);
        self::assertSame((31*18+288)*48*25,$first['score']);
        self::assertSame(288*48,$last['temporal']);
        self::assertSame(288*48,$last['score']);
        self::assertSame(50,$scan->frames());
        $this->expectExceptionMessage('scan.count');
        $scan->push(str_repeat('x',576));
    }

    public function testTruncatedGray(): void
    {
        $scan = new GrayScan(25);
        $scan->push(str_repeat('x',25*576-1));
        $this->expectExceptionMessage('scan.count');
        $scan->finish();
    }

    public function testSampling(): void
    {
        foreach ([1,2,3,4] as $n) {
            $s = GrayScan::sampling(array_fill(0,$n,1));
            self::assertSame(range(0,$n-1),array_column($s['windows'],'startSecond'));
            self::assertTrue($s['complete']);
            self::assertFalse($s['qualityMeasured']);
            self::assertSame([],$s['uncoveredFrames']);
        }
        $s = GrayScan::sampling([100,7,7,0,1,200,0,0,0,300]);
        self::assertSame([0,1,5,9],array_column($s['windows'],'startSecond'));
        self::assertSame([['start'],['highestRemaining'],['middle'],['end']],array_column($s['windows'],'reasons'));
        self::assertSame([[50,125],[150,225]],$s['uncoveredFrames']);
        self::assertSame([4,10],$s['fraction']);
        self::assertSame(100,$s['coveredFrames']);
        self::assertCount(30,GrayScan::sampling(array_fill(0,600,0))['windows']);
    }

    // Synthetic records exercise integer gate boundaries, never used as media evidence.
    private function fixture(): array
    {
        $sha = str_repeat('a',64);
        $r = ['schema'=>2,'sha256'=>$sha,'streams'=>[0,1],'seconds'=>10,'features'=>array_fill(0,10,0),
            'tools'=>['ffmpeg'=>$sha,'ffprobe'=>$sha], 'state'=>'insufficient_evidence','reason'=>'uncalibrated',
            'policy'=>'9c749a5ceacc5852a7c1479ee4e25459d4be4fb692349992c68627975bb75472'];
        $r['trial'] = ['windows'=>[0,1,5,9], 'feasible'=>true, 'rates'=>[240=>210000,360=>420000,720=>1500000]];
        foreach ([240=>350000,360=>700000,720=>2500000] as $h=>$rate) {
            foreach ([60,80,100] as $p) {
                $m = ['frames'=>100,'segments'=>array_fill(0,4,1),'low'=>0,'mean'=>1,'p5'=>1];
                $bytes = $h*$p;
                $point = ['bytes'=>$bytes,'rate'=>intdiv($rate*$p,100),'packetBps'=>2*$bytes,'same'=>$m,'display'=>$m,'reasons'=>[]];
                $r['trial']['grid'][$h][$p] = $point;
                if ($p === 80) continue;
                $id = $p === 100 ? 'B0' : 'B2';
                $point['packetBps'] = 8*$bytes/10;
                foreach (['same','display'] as $k) {
                    $point[$k]['frames'] = 250;
                    $point[$k]['segments'] = array_fill(0,10,1);
                }
                $r['products'][$id]['levels'][$h] = $point;
                $r['products'][$id]['reasons'] = [];
            }
        }
        return $r;
    }

    private function evaluate(array $r, ?string $digest = null): array
    {
        $a = ['complete'=>true,'analyzedFrames'=>250,'sha256'=>str_repeat('a',64),
            'video'=>['durationSeconds'=>10],'sampling'=>GrayScan::sampling(array_fill(0,10,0))];
        $raw = json_encode($r,JSON_THROW_ON_ERROR);
        return (new MeasuredLadder())->evaluate($a,$raw,$digest ?? hash('sha256',$raw));
    }

    public function testInsufficientEvidence(): void
    {
        $r = $this->fixture();
        self::assertSame('evidence.digest',$this->evaluate($r,'bad')['reason']);
        foreach (['source','windows','grid','metric','coverage','conflict'] as $reason) {
            $x = $r;
            switch ($reason) {
                case 'source': $x['sha256'] = str_repeat('b',64); break;
                case 'windows': $x['trial']['windows'][1] = 2; break;
                case 'grid': unset($x['trial']['grid'][240][100]); break;
                case 'metric': $x['trial']['grid'][360][60]['same']['segments'][0] = 2; break;
                case 'coverage': unset($x['products']['B0']['levels'][720]['display']); break;
                case 'conflict': $x['trial']['grid'][240][80]['display']['mean'] = .9; break;
            }
            $result = $this->evaluate($x);
            self::assertSame($reason,$result['reason']);
            self::assertNull($result['candidateBps']);
            self::assertFalse($result['evidenceComplete']);
        }
    }

    public function testQualityAndNoSolution(): void
    {
        $r = $this->fixture();
        $r['trial']['grid'][240][60]['same'] = ['frames'=>100,'segments'=>[.99,.99,1,1],'mean'=>.995,'p5'=>.99,'low'=>0];
        self::assertSame($r['trial']['rates'],$this->evaluate($r)['candidateBps']);
        $r['trial']['grid'][240][80]['display'] = ['frames'=>100,'segments'=>[.97,1,1,1],'mean'=>.9925,'p5'=>.97,'low'=>0];
        $reasons = ['display.mean','display.p5','display.local'];
        $r['trial']['grid'][240][80]['reasons'] = $reasons;
        self::assertSame($reasons,$this->evaluate($r)['measuredPoints'][240][80]['reasons']);
        $r['products']['B0']['reasons'] = ['floor'];
        self::assertSame('baseline',$this->evaluate($r)['reason']);
        $r = $this->fixture();
        foreach ([60,80,100] as $p) {
            $r['trial']['grid'][720][$p]['bytes'] = 10;
            $r['trial']['grid'][720][$p]['packetBps'] = 20;
        }
        $r['trial']['feasible'] = false;
        $r['trial']['rates'] = [240=>350000,360=>700000,720=>2500000];
        $r['products']['B2'] = $r['products']['B0'];
        $result = $this->evaluate($r);
        self::assertSame('no_solution',$result['reason']);
        self::assertNull($result['candidateBps']);
    }
}
