<?php
declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\AudioFingerprint\{Fingerprint, Generator, Matcher};
use FFMpeg\Episodes\AudioSegments;
use PHPUnit\Framework\TestCase;

final class EpisodeAudioTest extends TestCase
{
    private function service(): AudioSegments
    {
        return new AudioSegments(new Generator(), new Matcher(PHP_BINARY));
    }

    private function episode(): array
    {
        $row = ['id'=>'E1','version'=>'a','group'=>'S1','track'=>1,'intro'=>[0,10],'credits'=>[90,100]];
        foreach (['intro','credits'] as $type) {
            [$a,$b] = array_map(static fn($s)=>$s*11025, $row[$type]);
            $row['prints'][$type] = json_encode(['profile'=>Fingerprint::PROFILE,'tools'=>str_repeat('a',128),
                'window'=>true,'track'=>1,'stream'=>2,'originUs'=>0,'start'=>$a,'end'=>$b,'declared'=>1102500,
                'items'=>range(1,59),'timeline'=>['version'=>1,'containerUs'=>100000000,'durationTicks'=>1102500,
                    'sourceRate'=>11025,'samples'=>110250,'requested'=>[$a,$b],'pipe'=>[$a,$b],
                    'unanalysed'=>[[0,$a],[$b,1102500]],'pcmSha256'=>str_repeat('b',64)]]);
        }
        return $row;
    }

    public function testConfirmedAndChapterRemainDistinct(): void
    {
        $row = $this->episode();
        $row['manual']['intro'] = [10,70000];
        $row['chapter']['credits'] = AudioSegments::chapter(['start_time'=>'90','end_time'=>'99']);
        [$a,$b] = $this->service()->suggest([$row])['segments'];
        self::assertSame('manual',$a['source']);
        self::assertSame([10,70000],$a['suggested']);
        self::assertSame('chapter',$b['source']);
        self::assertSame([992250,1091475],$b['suggested']);
        self::assertTrue($b['review']);
    }

    public function testConflictKeepsHumanDecision(): void
    {
        $row = $this->episode();
        $row['manual']['credits'] = [992250,1091475];
        $row['chapter']['credits'] = [992250,1102500];
        $r = $this->service()->suggest([$row])['segments'][1];
        self::assertSame('conflict',$r['status']);
        self::assertSame($row['manual']['credits'],$r['manual']);
        self::assertNull($r['suggested']);
    }

    public function testRejectMultipleVersionsBeforeExtraction(): void
    {
        $row = $this->episode();
        $this->expectExceptionMessage('duplicate episode');
        $this->service()->prepare([$row,['version'=>'b']+$row]);
    }

    public function testRejectOtherSeason(): void
    {
        $row = $this->episode();
        $this->expectExceptionMessage('mixed group');
        $this->service()->suggest([$row,['group'=>'S2','id'=>'E2']+$row]);
    }

    public function testRejectMismatchedOrdinal(): void
    {
        $this->expectExceptionMessage('window identity');
        $this->service()->suggest([['track'=>0]+$this->episode()]);
    }

    public function testTooFewItemsNeverSupplyEvidence(): void
    {
        $row = $this->episode();
        $r = $this->service()->suggest([$row,['id'=>'E2']+$row,['id'=>'E3']+$row]);
        self::assertCount(6,$r['evidence']);
        foreach ($r['segments'] as $segment) {
            self::assertSame('insufficient_items',$segment['reason']);
            self::assertNull($segment['suggested']);
        }
    }

    public function testFinalRangesUseHalfOpenOrder(): void
    {
        $row = $this->episode();
        $row['manual']['intro'] = [100,400];
        foreach ([[500,700],[400,700],[300,700],[200,300],[0,90],[100,400]] as $tail) {
            $row['chapter']['credits'] = $tail;
            $segments = $this->service()->suggest([$row])['segments'];
            $ok = $tail[0] >= 400;
            self::assertSame([100,400],$segments[0]['manual']);
            self::assertSame($tail,$segments[1]['chapter']);
            foreach ($segments as $i=>$segment) {
                self::assertTrue($segment['review']);
                self::assertSame($ok ? 'candidate' : 'conflict',$segment['status']);
                self::assertSame($ok ? [] : ['intro_credits_order'],$segment['conflicts']);
                self::assertSame($ok ? ($i ? $tail : [100,400]) : null,$segment['suggested']);
            }
        }
    }

    public function testMissingOrConflictedSuggestionDoesNotSuppressOtherType(): void
    {
        $row = $this->episode();
        $row['manual']['intro'] = [200,600];
        [$head,$tail] = $this->service()->suggest([$row])['segments'];
        self::assertNull($tail['suggested']);
        self::assertSame([200,600],$head['suggested']);
        $row['chapter']['credits'] = [300,500];
        $row['manual']['credits'] = [300,510];
        [$head,$tail] = $this->service()->suggest([$row])['segments'];
        self::assertSame(['manual_vs_chapter'],$tail['conflicts']);
        self::assertSame([200,600],$head['suggested']);
    }

    public function testCancelBeforeComparison(): void
    {
        $row = $this->episode();
        $this->expectExceptionMessage('cancelled');
        $this->service()->suggest([$row,['id'=>'E2']+$row],1,static fn()=>true);
    }

    public function testDeadline(): void
    {
        $this->expectExceptionMessage('timeout');
        $this->service()->suggest([$this->episode()],1e-12);
    }
}
