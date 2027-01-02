<?php
declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\AudioFingerprint\{Fingerprint,Generator,Matcher};
use PHPUnit\Framework\TestCase;

final class AudioFingerprintTest extends TestCase
{
    private function data(): array
    {
        return ['profile'=>Fingerprint::PROFILE,'tools'=>str_repeat('a',128),'window'=>false,
            'track'=>0,'stream'=>1,'originUs'=>0,'start'=>0,'end'=>110250,'declared'=>110250,
            'items'=>array_fill(0,59,4294967295)];
    }

    private function window(int $count): Fingerprint
    {
        $end = max(10 * Fingerprint::RATE, Fingerprint::DELAY + $count * Fingerprint::STEP);
        return Fingerprint::fromJson(json_encode([
            'window'=>true, 'end'=>$end, 'declared'=>$end, 'items'=>range(1, $count),
        ] + $this->data(), JSON_THROW_ON_ERROR));
    }

    public function testShortPairsSkipMatcherProcess(): void
    {
        $matcher = new Matcher(PHP_BINARY);
        $long = $this->window(65);
        $expected = ['status'=>'insufficient','reason'=>'insufficient_items','count'=>0,
            'review'=>true,'scope'=>'audio','distance'=>null,'offset'=>null,'coverage'=>[0,0]];
        foreach ([59, 64] as $count) {
            $short = $this->window($count);
            self::assertSame($expected, $matcher->compare($short, $short));
            self::assertSame($expected, $matcher->compare($short, $long));
            self::assertSame($expected, $matcher->compare($long, $short));
            self::assertSame([], $matcher->search($long, [$short]));
        }
    }

    public function testLowDiversityOnEitherSideTakesPriority(): void
    {
        $matcher = new Matcher(PHP_BINARY);
        $low = Fingerprint::fromJson(json_encode($this->data()));
        $short = $this->window(59);
        self::assertSame('low_diversity', $matcher->compare($short, $low)['reason']);
        self::assertSame('low_diversity', $matcher->compare($low, $short)['reason']);
    }

    private function longWindow(): array
    {
        $start = 7020 * Fingerprint::RATE;
        $end = $start + 10 * Fingerprint::RATE;
        $duration = 7200 * Fingerprint::RATE;
        return ['window'=>true, 'start'=>$start, 'end'=>$end, 'declared'=>$duration,
            'timeline'=>['version'=>1, 'containerUs'=>7200000000, 'sourceRate'=>11025,
                'durationTicks'=>$duration, 'requested'=>[$start,$end], 'pipe'=>[$start-11025,$end],
                'samples'=>110250, 'unanalysed'=>[[0,$start],[$end,$duration]], 'pcmSha256'=>str_repeat('f',64)]] + $this->data();
    }

    public function testWindowKeepsAbsoluteSamplePositions(): void
    {
        $data = $this->longWindow();
        self::assertSame($data, Fingerprint::fromJson(json_encode($data))->jsonSerialize());
    }

    public function testLongPositionsRequireTimeline(): void
    {
        $data = $this->longWindow();
        unset($data['timeline']);
        $this->expectException(\InvalidArgumentException::class);
        Fingerprint::fromJson(json_encode($data));
    }

    public function testRejectUncoveredRequestedSample(): void
    {
        $data = $this->longWindow();
        --$data['timeline']['pipe'][1];
        $this->expectExceptionMessage('window timeline');
        Fingerprint::fromJson(json_encode($data));
    }

    public function testShortWholeCannotClaimWindowMetadata(): void
    {
        $this->expectExceptionMessage('window timeline');
        Fingerprint::fromJson(json_encode($this->data() + $this->longWindow()));
    }

    public function testUnsignedRoundTrip(): void
    {
        $json = json_encode($this->data());
        self::assertSame($json, json_encode(Fingerprint::fromJson($json)));
    }

    public function testRejectUnknownVersion(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Fingerprint::fromJson(json_encode(['profile'=>'other'] + $this->data()));
    }

    public function testRejectPartialSequence(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Fingerprint::fromJson(json_encode(['items'=>[1]] + $this->data()));
    }

    public function testLazyDependency(): void
    {
        self::assertTrue(class_exists(\FFMpeg\FFProbe::class));
        self::assertTrue(class_exists(\FFMpeg\FFMpeg::class));
        $g = new Generator('/not-installed/fpcalc');
        $this->expectExceptionMessage('tool.fpcalc');
        $g->generate(__FILE__, 0);
    }

    public function testCandidateLimit(): void
    {
        $fp = Fingerprint::fromJson(json_encode($this->data()));
        $this->expectException(\InvalidArgumentException::class);
        (new Matcher())->search($fp, array_fill(0,51,$fp));
    }
}
