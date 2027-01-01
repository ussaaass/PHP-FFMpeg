<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\FFMpeg;
use FFMpeg\Loudness\{DigitalSilence, LoudnessNormalizer, LoudnessException, LoudnessPolicy, Measurement};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class LoudnessTest extends TestCase
{
    private string $dir;
    private LoudnessNormalizer $service;
    private const STEP = 'sine=r=48000:d=10,volume=if(lt(t\,5)\,0.5\,1):eval=frame';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/loudness-'.bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        $this->service = new LoudnessNormalizer();
    }

    protected function tearDown(): void
    {
        self::assertSame([], glob($this->dir.'/.f12-*'));
        foreach (glob($this->dir.'/*') as $file) unlink($file);
        rmdir($this->dir);
    }

    private function clip(string $expr = self::STEP, string $name = 'private.wav', array $more = []): string
    {
        $file = $this->dir.'/'.$name;
        (new Process(['ffmpeg','-v','error','-f','lavfi','-i',$expr,...$more,$file]))->mustRun();
        return $file;
    }

    private function failure(callable $operation, string $reason): void
    {
        try {
            $operation();
            self::fail('Expected rejection');
        } catch (LoudnessException $e) {
            self::assertSame($reason, $e->reason(), $e->getMessage());
            self::assertStringNotContainsString($this->dir, $e->getMessage());
        }
    }

    public function testPolicyAndSchema(): void
    {
        foreach ([['integrated'=>NAN],['truePeak'=>INF],['maxGain'=>-1],['range'=>0],['integrated'=>-16.001],
            ['truePeak'=>1],['sampleRate'=>'48000'],['dualMono'=>1],['encoder'=>'-map'],['mode'=>'invalid'],['tolerance'=>-1]] as $bad) {
            try { LoudnessPolicy::create(...$bad); self::fail(); } catch (\InvalidArgumentException $e) { self::assertNotEmpty($e->getMessage()); }
        }
        $v = ['input_i'=>'-20.21','input_lra'=>'2.10','input_tp'=>'-11.00','input_thresh'=>'-30.21','target_offset'=>'0.22',
            'output_i'=>'-16.22','output_tp'=>'-7.01','output_lra'=>'2.13','output_thresh'=>'-26.21','normalization_type'=>'linear'];
        $prefix = "diagnostic {}\n[loudnorm@t2 @ 0x123] \n";
        $log = $prefix.json_encode(array_reverse($v), JSON_PRETTY_PRINT)."\nother";
        $m = Measurement::parse($log, 2);
        $tiny = str_replace(['-20.21','-11.00','-16.22','-7.01','0.22'],['-inf','-6466.12','-inf','-6466.12','inf'],$log);
        self::assertSame(-6466.12,Measurement::parse($tiny,2)->truePeakDbtp());
        self::assertSame(-20.21, $m->integratedLufs());
        self::assertStringContainsString('measured_I=-20.21:measured_TP=-11.00:measured_LRA=2.10:measured_thresh=-30.21:offset=0.22', LoudnessPolicy::create()->filter(2,$m));
        foreach ([str_replace('-6466.12','-6466.13',$tiny),$log."\n".$log,substr($log,0,-10),str_replace('{', '{"input_i":"0",', $log),str_repeat('x',1048577),
            str_replace('t2','t3',$log),str_replace('-20.21','nan',$log),str_replace('-11.00','+inf',$log)] as $bad) {
            try { Measurement::parse($bad, 2); self::fail(); } catch (\UnexpectedValueException $e) { self::assertNotEmpty($e->getMessage()); }
        }
    }

    public function testTailBiasCannotVerifyTheWrongIntegratedLevel(): void
    {
        $source = $this->clip('aevalsrc=sin(2*PI*440*t)*if(lt(t\,2)\,0.2\,0.075):s=48000:d=5');
        $out = $this->dir.'/corrected.flac';
        $r = $this->service->normalize($source,$out);
        $t = $r->tracks()[0];
        self::assertSame('linear',$t['actualMode']);
        self::assertSame('passed',$t['verificationStatus']);
        self::assertEqualsWithDelta(-20.87,$r->inputMeasurement()->integratedLufs(),.02);
        self::assertEqualsWithDelta(-16,$r->outputMeasurement()->integratedLufs(),.02);
        self::assertSame(47,$t['encodedReference']['blocks']);
        self::assertSame(round($t['encodedReference']['integrated']+16,3),$t['integratedDeviation']);
        self::assertEqualsWithDelta(-16,$this->service->measure($out)->inputMeasurement()->integratedLufs(),.02);
        self::assertGreaterThanOrEqual(0,$t['truePeakMargin']);

        $wrapper = $this->dir.'/untrimmed';
        file_put_contents($wrapper, <<<'PHP'
#!/usr/bin/env php
<?php
$argv[0] = 'ffmpeg';
if (in_array('-n',$argv,true)) {
    $k = array_search('-filter:0',$argv,true)+1;
    $argv[$k] = preg_replace('/,volume=[^,]+/', '', $argv[$k]);
}
exit(proc_close(proc_open($argv, [STDIN, STDOUT, STDERR], $pipes)));
PHP);
        chmod($wrapper,0700);
        $bad = $this->dir.'/bad.flac';
        try {
            (new LoudnessNormalizer($wrapper))->normalize($source,$bad);
            self::fail('Uncorrected output published');
        } catch (LoudnessException $e) {
            self::assertSame('integrated',$e->reason());
            self::assertSame('verifyLoudness',$e->stage());
            self::assertGreaterThan(1.4,$e->tracks()[0]['integratedDeviation']);
            self::assertFileDoesNotExist($bad);
        }
    }

    public function testDynamicRangeFallbackAfterSilentLeadIn(): void
    {
        $source = $this->clip('aevalsrc=sin(2*PI*440*t)*0.1*gte(t\,2.9):s=48000:d=5');
        $r = $this->service->normalize($source,$this->dir.'/lead.flac');
        $t = $r->tracks()[0];
        self::assertSame('dynamic',$t['actualMode']);
        self::assertSame('range',$t['fallbackReason']);
        self::assertSame(1,$t['attempts']);
        self::assertEqualsWithDelta(-16,$t['preview']['integrated']+$t['postGain'],.001);
        self::assertEqualsWithDelta(-16,$r->outputMeasurement()->integratedLufs(),.02);
        self::assertGreaterThanOrEqual(0,$t['truePeakMargin']);
    }

    public function testMediaApiLinearAndResampling(): void
    {
        $audio = FFMpeg::create()->open($this->clip());
        $first = $audio->measureLoudness();
        self::assertFalse($first->verified());
        $r = $audio->normalizeLoudness($this->dir.'/out.flac', LoudnessPolicy::create(sampleRate:44100));
        self::assertTrue($r->verified());
        self::assertSame('linear',$r->tracks()[0]['actualMode']);
        self::assertSame(44100,$r->tracks()[0]['outputSampleRate']);
        self::assertEqualsWithDelta(-16,$r->outputMeasurement()->integratedLufs(),.5);
        self::assertLessThanOrEqual(-1.5,$r->outputMeasurement()->truePeakDbtp());
        self::assertStringNotContainsString('private.wav',json_encode($r, JSON_THROW_ON_ERROR));
    }

    public function testSilenceGatingShortAndGain(): void
    {
        $out = $this->dir.'/out.flac';
        $r = $this->service->normalize($this->clip('anullsrc=r=48000','silence.wav',['-t','0.1']),$out);
        self::assertSame('skipped_silence',$r->status());
        self::assertNull($r->inputMeasurement()->integratedLufs());
        self::assertFalse($r->verified());
        self::assertJson(json_encode($r, JSON_THROW_ON_ERROR));
        foreach (['short'=>'sine=d=1','gain'=>'sine=d=5,volume=0.03','unmeasurable'=>'sine=d=5,volume=0.0005'] as $reason=>$expr) {
            $src = $this->clip($expr,$reason.'.wav');
            $this->failure(fn () => $this->service->normalize($src,$out),$reason);
        }
        self::assertFileDoesNotExist($out);
    }

    public function testModesAndPeakReadback(): void
    {
        $src = $this->clip('aevalsrc=0.08*sin(2*PI*500*t)+if(lt(mod(t\,1)\,0.001)\,0.8\,0):d=8:s=48000','hit.wav',['-c:a','pcm_f32le']);
        $out = $this->dir.'/out.flac';
        $this->failure(fn () => $this->service->normalize($src,$out,LoudnessPolicy::create(mode:'linear_only')), 'mode');
        $r = $this->service->normalize($src,$out);
        self::assertSame('peak',$r->tracks()[0]['fallbackReason']);
        self::assertSame('dynamic',$r->tracks()[0]['actualMode']);
        try {
            $aac = $this->service->normalize($src,$this->dir.'/out.m4a',LoudnessPolicy::create(mode:'dynamic'));
            self::assertLessThanOrEqual(-1.5,$aac->outputMeasurement()->truePeakDbtp());
        } catch (LoudnessException $e) {
            self::assertSame('true_peak',$e->reason());
            self::assertLessThan(0,$e->tracks()[0]['truePeakMargin']);
            self::assertFileDoesNotExist($this->dir.'/out.m4a');
        }
    }

    public function testMultiTrackVideoAndCopy(): void
    {
        $src = $this->clip('testsrc2=s=96x64:r=10:d=10','movie.mkv',['-f','lavfi','-i',self::STEP,'-f','lavfi','-i',
            'sine=f=900:r=44100:d=10','-map','0','-map','1','-map','2','-c:v','libx264','-c:a','flac','-metadata:s:a:0','language=eng','-metadata:s:a:1','language=jpn']);
        $video = FFMpeg::create()->open($src);
        $p = LoudnessPolicy::create();
        $r = $video->normalizeLoudness($this->dir.'/one.mkv',[2=>$p]);
        self::assertSame([2],array_keys($r->tracks()));
        self::assertSame(44100,$r->tracks()[2]['outputSampleRate']);
        $events = [];
        $r = $video->normalizeLoudness($this->dir.'/both.mkv',[1=>$p,2=>LoudnessPolicy::create(integrated:-23)],
            static function ($event) use (&$events) { $events[] = $event; });
        $checks = array_filter($events, static fn ($event) => $event['stage'] === 'verifyLoudness');
        self::assertSame([0,50,50,100],array_column($checks,'stagePercent'));
        self::assertSame([1,1,2,2],array_column($checks,'streamIndex'));
        self::assertLessThan(100,max(array_column($events,'percent')));
        self::assertEqualsWithDelta(-23,$r->outputMeasurement(2)->integratedLufs(),.5);
        self::assertEqualsWithDelta(-16,$r->outputMeasurement(1)->integratedLufs(),.5);
        $this->failure(fn () => $video->measureLoudness([0=>$p]),'selection');
    }

    public function testSampleClockAcrossModesAndSelection(): void
    {
        $gap = 'asetpts=PTS+gte(T\,5)/TB';
        $source = $this->clip(self::STEP, 'gap.mkv', ['-af',$gap,'-c:a','flac']);
        $auto = $this->clip('sine=r=48000:d=10', 'auto.mkv', ['-af',$gap,'-c:a','flac']);
        $out = $this->dir.'/rejected.mkv';
        foreach (['linear_only','dynamic','auto'] as $mode) {
            $policy = LoudnessPolicy::create(mode:$mode);
            $this->failure(fn () => $this->service->normalize($mode === 'auto' ? $auto : $source,$out,$policy), 'discontinuous_audio');
            self::assertFileDoesNotExist($out);
            $clean = $this->clip($mode === 'auto' ? 'sine=r=48000:d=10' : self::STEP, $mode.'.wav');
            $track = $this->service->normalize($clean,$this->dir.'/'.$mode.'.flac',$policy)->tracks()[0];
            self::assertSame($mode === 'linear_only' ? 'linear' : 'dynamic', $track['actualMode']);
            self::assertSame($mode === 'auto', $track['fallback']);
        }
        $pair = $this->clip(self::STEP,'pair.mkv',['-i',$source,'-map','0','-map','1','-c:a:0','flac','-c:a:1','copy']);
        $this->failure(fn () => $this->service->normalize($pair,$out), 'discontinuous_audio');
        self::assertTrue($this->service->normalize($pair,$out,[0=>LoudnessPolicy::create()])->verified());
        $late = $this->clip(self::STEP,'late.mkv',['-af','asetpts=PTS+0.25/TB','-c:a','flac']);
        $track = $this->service->normalize($late,$this->dir.'/late-out.mkv')->tracks()[0];
        self::assertEqualsWithDelta(.25,$track['outputTimeline']['start'],.001);
    }

    public function testOutputGapRejectedBeforePublication(): void
    {
        $wrapper = $this->dir.'/encoder';
        file_put_contents($wrapper, <<<'PHP'
#!/usr/bin/env php
<?php
$argv[0] = 'ffmpeg';
if (in_array('-n', $argv, true)) $argv[array_search('-filter:0', $argv, true)+1] .= ',asetpts=PTS+gte(T\,5)/TB';
exit(proc_close(proc_open($argv, [STDIN, STDOUT, STDERR], $pipes)));
PHP);
        chmod($wrapper,0700);
        $output = $this->dir.'/out.mkv';
        try {
            (new LoudnessNormalizer($wrapper))->normalize($this->clip(),$output);
            self::fail('Unexpected publication');
        } catch (LoudnessException $e) {
            self::assertSame('integrity',$e->stage());
            self::assertSame('discontinuous_audio',$e->reason());
            self::assertFileDoesNotExist($output);
        }
    }

    public function testSignedZerosAndSubnormalChunks(): void
    {
        $out = $this->dir.'/silent.flac';
        foreach (['1','-1'] as $gain) {
            $source = $this->clip('anullsrc=r=48000:cl=mono',$gain.'.wav',
                ['-t','4','-af','aformat=sample_fmts=dbl,volume='.$gain.':precision=double','-c:a','pcm_f64le']);
            $r = $this->service->normalize($source,$out);
            self::assertSame('skipped_silence',$r->status());
            self::assertFalse($r->verified());
        }
        $tiny = $this->clip('aevalsrc=1e-12:s=48000:d=4','tiny.wav',['-c:a','pcm_f64le']);
        $this->failure(fn () => $this->service->normalize($tiny,$out),'unmeasurable');
        self::assertFileDoesNotExist($out);
        foreach ([1,3,7,8,9,15,17] as $size) {
            foreach ([0,1] as $bit) {
                $scan = new DigitalSilence();
                foreach (str_split(pack('P*',0,PHP_INT_MIN,$bit),$size) as $part) $scan->consume($part);
                self::assertSame(!$bit,$scan->complete(3));
            }
        }
        $scan->consume("\0");
        $this->expectException(\UnexpectedValueException::class);
        $scan->complete(3);
    }

    public function testSurroundAndPublication(): void
    {
        $src = $this->clip(self::STEP.',pan=5.1|c0=c0|c1=c0|c2=c0|c3=c0|c4=c0|c5=c0','six.flac');
        $out = $this->dir.'/out.flac';
        $r = $this->service->normalize($src,$out);
        self::assertSame('5.1',$r->tracks()[0]['outputChannelLayout']);
        $hash = hash_file('sha256',$out);
        $this->failure(fn () => $this->service->normalize($src,$out),'conflict');
        self::assertSame($hash,hash_file('sha256',$out));
        $this->failure(fn () => (new LoudnessNormalizer(timeout:.02))->measure($src,null,static fn () => usleep(40000)),'timeout');
        $this->failure(fn () => $this->service->normalize($src,$this->dir.'/fail.flac',null,static function ($event) {
            if ($event['stage'] === 'publish') throw new \RuntimeException('private');
        }),'callback');
        self::assertFileDoesNotExist($this->dir.'/fail.flac');
    }
}
