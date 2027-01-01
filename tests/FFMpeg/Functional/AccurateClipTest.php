<?php

namespace Tests\FFMpeg\Functional;

use FFMpeg\Clipping\{AccurateClipper,ClipException,Execution,Interval};
use FFMpeg\Coordinate\TimeCode;
use FFMpeg\FFMpeg;
use PHPUnit\Framework\TestCase;

final class AccurateClipTest extends TestCase
{
    private string $root;
    private string $source;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/f13-'.bin2hex(random_bytes(8));
        mkdir($this->root,0700);
        $this->source = $this->root.'/input.mkv';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/*') as $path) unlink($path);
        self::assertSame([],glob($this->root.'/.f13-*'));
        rmdir($this->root);
    }

    private function fixture(string $variant=''): void
    {
        $args = ['ffmpeg','-v','error','-f','lavfi','-i','testsrc2=size=96x48:rate=25:duration=4',
            '-itsoffset',$variant==='late' ? '0.25' : '0','-f','lavfi','-i','aevalsrc=0.7*eq(mod(n\,4800)\,0):s=48000:d=4',
            '-c:v','libx264','-threads:v','1','-g','25','-x264-params','scenecut=0:b-adapt=0','-bf','3',
            '-c:a','flac','-sample_fmt','s16','-frame_size','4800'];
        if ($variant==='vfr') array_push($args,'-vf','select=not(eq(mod(n\,5)\,1))','-vsync','vfr');
        if ($variant==='gap') array_splice($args,-6,6,['-af','aselect=not(between(t\,1\,1.4))','-c:a','pcm_s16le']);
        if ($variant==='vfr' && preg_match('/version (?:[6-9]|\d\d)\./',shell_exec('ffmpeg -version'))) $args[count($args)-2]='-fps_mode';
        $p = proc_open([...$args,$this->source],[],$pipes);
        self::assertSame(0,proc_close($p));
    }

    public function testTicksAndLegacyRounding(): void
    {
        foreach ([[.005,'00:00:00.01',0],[.999,'00:00:00.100',0],[1.001,'00:00:01.00',1],[59.999,'00:00:59.100',59],[1001/30000,'00:00:00.03',0]] as [$s,$string,$whole]) {
            $t=TimeCode::fromSeconds($s);
            self::assertSame($string,(string)$t);
            self::assertEquals($whole,$t->toSeconds());
        }
        self::assertSame([1001000,2002000,30000],Interval::duration(1001,1001,30000)->absolute(0));
        foreach ([[-1,1,1],[1,1,1],[0,1,0],[0,1,'2'],[true,2,1],[INF,2,1],[0,NAN,1]] as $args) {
            try { Interval::ticks(...$args); self::fail(); } catch (\InvalidArgumentException $e) { self::assertNotEmpty($e->getMessage()); }
        }
        try { (new AccurateClipper())->clip('x','y',Interval::milliseconds(0),false); self::fail(); } catch (\InvalidArgumentException $e) { self::assertNotEmpty($e->getMessage()); }
        $this->expectException(\OverflowException::class);
        Interval::duration(PHP_INT_MAX,1,1);
    }

    public function testCompactFrameSideDataSeparator(): void
    {
        $video6 = 'frame|stream_index=0|key_frame=1|pts=0|pkt_duration=40|duration=40|width=96|height=48|pix_fmt=yuv420p|';
        $video9 = 'frame|stream_index=0|key_frame=1|pts=0|duration=40|width=96|height=48|pix_fmt=yuv420p';
        $audio = 'frame|stream_index=1|key_frame=1|pts=0|duration=100|sample_fmt=s16|nb_samples=4800|channels=1';
        $command = static fn(string $text) => [PHP_BINARY, '-n', '-r', 'echo $argv[1];', $text];
        $run = new Execution(10, null);
        $run->stage('scan');
        $rows = [];
        $run->rows($command("$video6\n$video9\n$audio\n"), 'frame', static function ($row) use (&$rows) {
            $rows[] = $row;
        });
        self::assertCount(3, $rows);
        self::assertSame('40', $rows[0]['pkt_duration']);
        unset($rows[0]['pkt_duration']);
        self::assertSame($rows[1], $rows[0]);
        self::assertSame('yuv420p', $rows[1]['pix_fmt']);
        self::assertSame('4800', $rows[2]['nb_samples']);

        foreach ([
            ['frame', $video9."|pts=1|\n", 'row'],
            ['frame', $video9."||channels=1\n", 'row'],
            ['frame', $video9."|broken|\n", 'row'],
            ['frame', $video6."|\n", 'row'],
            ['frame', "frame|\n", 'row'],
            ['frame', $video6, 'truncated'],
            ['frame', str_pad($video9, 8192, '0')."|\n", 'row'],
            ['packet', "packet|stream_index=0|pts=0|\n", 'row'],
        ] as [$kind, $text, $reason]) {
            try {
                $run->rows($command($text), $kind, static function () { self::fail('Invalid row delivered'); });
                self::fail('Invalid row ignored');
            } catch (ClipException $e) {
                self::assertSame(['scan', $reason], [$e->report()['stage'], $e->report()['reason']]);
            }
        }
    }

    public function testCopyAndFallback(): void
    {
        $this->fixture();
        $v=FFMpeg::create()->open($this->source);
        $partial=(bool)preg_match('/-drop\s+<string>/',shell_exec('ffmpeg -hide_banner -h bsf=noise'));
        $aligned=Interval::milliseconds(1000,3000);
        if (!$partial) {
            try { $v->clipAccurately($aligned,$this->root.'/strict.mkv','copy'); self::fail(); }
            catch (ClipException $e) { self::assertSame('missing_packet_selector',$e->report()['reason']); }
            self::assertSame('reencode',$v->clipAccurately($aligned,$this->root.'/auto.mkv')->jsonSerialize()['actualMode']);
        }
        $a=$v->clipAccurately($partial ? $aligned : Interval::milliseconds(0),$this->root.'/a.mkv',AccurateClipper::COPY_ONLY)->jsonSerialize();
        self::assertSame('copy',$a['actualMode']);
        self::assertSame($partial ? [50,96000] : [100,192000],array_column($a['attempts'][0]['actual'],'total'));
        self::assertSame(array_column($a['expected'],'packetDigest'),array_column($a['attempts'][0]['actual'],'packetDigest'));
        $cut=Interval::microseconds(1000001,3000001);
        $b=$v->clipAccurately($cut,$this->root.'/b.mkv')->jsonSerialize();
        self::assertSame('random_access',$b['fallback']);
        self::assertSame(26,$b['expected'][0]['from']);
        self::assertSame(48001,$b['expected'][1]['from']);
        self::assertSame('reencode',$b['actualMode']);
        try { $v->clipAccurately($cut,$this->root.'/c.mkv','copy'); self::fail(); }
        catch (ClipException $e) { self::assertSame([],$e->report()['attempts']); }
        $legacy = $v->clip(TimeCode::fromSeconds(1));
        self::assertSame($v, $legacy->getVideo());
        try { $legacy->clipAccurately($cut, $this->root.'/nested.mkv'); self::fail(); }
        catch (\InvalidArgumentException $e) { self::assertFileDoesNotExist($this->root.'/nested.mkv'); }
        $v->filters()->clip(TimeCode::fromSeconds(1));
        $this->expectException(\InvalidArgumentException::class);
        $v->clipAccurately($cut,$this->root.'/d.mkv');
    }

    public function testRejectedCandidateRetriesFromOriginalOnce(): void
    {
        $this->fixture();
        $wrapper = $this->root.'/short-copy';
        // Only the copy command is shortened. Keep probe and raw decode unmodified.
        file_put_contents($wrapper, <<<'PHP'
#!/usr/bin/env php
<?php
$args = array_slice($argv, 1);
if (in_array('-n', $args, true) && in_array('copy', $args, true)) {
    array_splice($args, -1, 0, ['-t', '2']);
}
exit(proc_close(proc_open(['ffmpeg', ...$args], [], $pipes)));
PHP);
        chmod($wrapper, 0700);
        $service = new AccurateClipper($wrapper);
        $range = Interval::milliseconds(0);
        $report = $service->clip($this->source, $this->root.'/auto.mkv', $range)->jsonSerialize();
        self::assertSame(['copy', 'reencode'], array_column($report['attempts'], 'mode'));
        self::assertSame('endpoint', $report['fallback']);
        self::assertSame(100, $report['attempts'][1]['actual'][0]['total']);
        self::assertSame($report['sourceDigests'], $report['attempts'][1]['digests']);
        try {
            $service->clip($this->source, $this->root.'/strict.mkv', $range, AccurateClipper::COPY_ONLY);
            self::fail('A shortened copy must fail');
        } catch (ClipException $failure) {
            self::assertSame('endpoint', $failure->report()['reason']);
            self::assertCount(1, $failure->report()['attempts']);
            self::assertFileDoesNotExist($this->root.'/strict.mkv');
        }
    }

    public function testEofAndOffsets(): void
    {
        $this->fixture('late');
        $r=(new AccurateClipper())->clip($this->source,$this->root.'/a.mkv',Interval::milliseconds(0),'reencode')->jsonSerialize();
        self::assertSame(250,$r['attempts'][0]['actual'][1]['firstMs']);
        self::assertSame(180000,$r['attempts'][0]['actual'][1]['total']);
    }

    public function testVfr(): void
    {
        $this->fixture('vfr');
        $r=(new AccurateClipper())->clip($this->source,$this->root.'/a.mkv',Interval::milliseconds(200,2200),'reencode')->jsonSerialize();
        self::assertSame(40,$r['expected'][0]['count']);
        self::assertSame($r['expected'][0]['displayDigest'],$r['attempts'][0]['actual'][0]['displayDigest']);
    }

    public function testGap(): void
    {
        $this->fixture('gap');
        $this->expectExceptionMessage('audio_clock');
        (new AccurateClipper())->clip($this->source,$this->root.'/a.mkv',Interval::milliseconds(0));
    }

    public function testTinyLeadingAudioPacketDoesNotDuplicateZeroPts(): void
    {
        $this->fixture();
        // Four samples remain before the 4800-sample FLAC boundary.
        $range = Interval::ticks(4796, 23996, 48000);
        $report = (new AccurateClipper())->clip($this->source, $this->root.'/tiny.mkv', $range)->jsonSerialize();
        self::assertTrue($report['expected'][1]['reblock']);
        self::assertSame(19200, $report['attempts'][0]['actual'][1]['total']);
        self::assertSame($report['sourceDigests'], $report['attempts'][0]['digests']);
    }

    public function testSampleClockOverflow(): void
    {
        $this->fixture();
        $this->expectExceptionMessage('scan: overflow');
        (new AccurateClipper())->clip($this->source, $this->root.'/huge.mkv', Interval::ticks(0, 2**53, 1));
    }

    public function testConcurrentWriters(): void
    {
        $this->fixture();
        $target = $this->root.'/winner.mkv';
        $args = [PHP_BINARY, '-d', 'memory_limit=32M', dirname(__DIR__,3).'/experiments/f13/clip.php',
            $this->source, $target, '[0,null,1]', 'auto'];
        $writers = [];
        for ($i = 0; $i < 3; ++$i) {
            $process = proc_open($args, [1=>['pipe','w']], $pipes);
            $writers[] = [$process, $pipes[1]];
        }
        $wins = 0;
        foreach ($writers as [$process, $pipe]) {
            $report = json_decode(stream_get_contents($pipe), true, 32, JSON_THROW_ON_ERROR);
            fclose($pipe);
            self::assertSame(0, proc_close($process));
            if ($report['verified']) ++$wins;
            else self::assertSame('conflict', $report['reason']);
        }
        self::assertSame(1, $wins);
        self::assertSame(1, stat($target)['nlink']);
    }

    private function clockFixture(string $name, string $shift = '0', int $rate = 48000, int $size = 960, bool $multi = false): string
    {
        $path = $this->root.'/'.$name.'.mkv';
        $args = ['ffmpeg','-v','error','-f','lavfi','-i','testsrc2=s=96x48:r=25:d=4',
            '-f','lavfi','-i',"aevalsrc='0.8*eq(mod(n,12000),17)':s=$rate:d=4,asetnsamples=n=$size:p=0",
            '-map','0:v','-map','1:a','-c:v','libx264','-threads:v','1','-c:a','pcm_s16le'];
        if ($multi) array_push($args,'-map','1:a');
        $process = proc_open([...$args, $multi ? '-filter:a:1' : '-filter:a:0', "asetpts='PTS+$shift'", $path], [], $pipes);
        self::assertSame(0, proc_close($process));
        return $path;
    }

    public function testDiscontinuousPulseWindowsNeverPublish(): void
    {
        foreach (['48*gte(T,2)', '(-48)*gte(T,2)', '48*gte(T,2)-96*gt(T,3)', '48*gte(T,2)'] as $k=>$shift) {
            $src = $this->clockFixture('clock'.$k, $shift, 48000, 960, $k===3);
            $hash = hash_file('sha256', $src);
            foreach ([[2501,2701],[2300,2501],[3249,3449]] as [$a,$b]) {
                $target = $this->root.'/invalid.mkv';
                try {
                    (new AccurateClipper())->clip($src, $target, Interval::milliseconds($a,$b));
                    self::fail('Untrusted pulse mapping');
                } catch (ClipException $e) {
                    $r = $e->report();
                    self::assertSame(['scan','audio_clock',[],false,false], [$r['stage'],$r['reason'],$r['attempts'],$r['verified'],$r['published']]);
                    self::assertSame($k===3 ? 2 : 1, $r['clockFailure']['track']);
                    self::assertFileDoesNotExist($target);
                    self::assertSame($hash, hash_file('sha256', $src));
                }
            }
        }
    }

    public function testFractionalPacketsAndPulseEdges(): void
    {
        foreach ([44100,48000] as $rate) {
            $src = $this->clockFixture('pcm'.$rate, '0', $rate, 1024);
            $r = (new AccurateClipper())->clip($src, $this->root.'/'.$rate.'.mkv', Interval::milliseconds(103,3103))->jsonSerialize();
            self::assertGreaterThan(0.5, $r['expected'][1]['clockSpanMs']);
            self::assertLessThan(1, $r['expected'][1]['clockSpanMs']);
            self::assertSame($rate*3, $r['attempts'][0]['actual'][1]['total']);
        }
        $src = $this->clockFixture('pulse');
        foreach ([[2501,2701,[]],[2300,2501,[9617]]] as [$a,$b,$expected]) {
            $dest = $this->root.'/pulse'.$a.'.mkv';
            (new AccurateClipper())->clip($src, $dest, Interval::milliseconds($a,$b));
            $p = proc_open(['ffmpeg','-v','error','-i',$dest,'-map','0:a','-f','s16le','-'], [1=>['pipe','w']], $pipes);
            $samples = array_values(unpack('v*', stream_get_contents($pipes[1])));
            fclose($pipes[1]);
            self::assertSame(0, proc_close($p));
            self::assertSame($expected, array_keys(array_filter($samples)));
        }
    }

    public function testCandidateClockAndScanDeadline(): void
    {
        $src = $this->clockFixture('valid');
        $wrapper = $this->root.'/shift';
        file_put_contents($wrapper, <<<'PHP'
#!/usr/bin/env php
<?php
$args = array_slice($argv, 1);
if (in_array('-n',$args,true) && ($i = array_search('-filter:1',$args,true)) !== false) {
    $args[$i+1] .= ",asetpts='PTS+48*gte(T,2)'";
}
exit(proc_close(proc_open(['ffmpeg', ...$args], [], $pipes)));
PHP);
        chmod($wrapper,0700);
        foreach (['verify'=>'audio_clock','scan'=>'timeout'] as $stage=>$reason) {
            $dest = $this->root.'/bad.mkv';
            try {
                $service = new AccurateClipper($stage==='scan' ? 'ffmpeg' : $wrapper, 'ffprobe', $stage==='scan' ? 3 : 30);
                $service->clip($src,$dest,Interval::milliseconds(0),'reencode', static function ($s) use ($stage) {
                    if ($s==='scan' && $stage==='scan') usleep(3100000);
                });
                self::fail();
            } catch (ClipException $e) {
                $r = $e->report();
                self::assertSame([$stage,$reason,false,false], [$r['stage'],$r['reason'],$r['verified'],$r['published']]);
                self::assertFileDoesNotExist($dest);
            }
        }
    }

    public function testRaceRewriteAndTimeout(): void
    {
        $this->fixture();
        foreach (['conflict','identity','timeout'] as $reason) {
            $target=$this->root.'/'.$reason.'.mkv';
            try {
                (new AccurateClipper('ffmpeg','ffprobe',$reason==='timeout' ? .001 : 30))->clip($this->source,$target,Interval::milliseconds(0),'auto',function ($stage) use ($reason,$target) {
                    if ($stage==='probe' && $reason==='timeout') usleep(5000);
                    if ($stage!=='publish') return;
                    if ($reason==='conflict') file_put_contents($target,'existing');
                    else file_put_contents(glob($this->root.'/.f13-*/*.mkv')[0],'changed');
                });
                self::fail();
            } catch (ClipException $e) {
                self::assertSame($reason,$e->report()['reason']);
                self::assertFalse($e->report()['verified']);
                if ($reason==='conflict') self::assertSame('existing',file_get_contents($target));
                else self::assertFileDoesNotExist($target);
            }
        }
    }
}
