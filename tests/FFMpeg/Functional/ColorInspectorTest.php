<?php
declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Inspection\{ColorInspector, MediaInspector};
use PHPUnit\Framework\TestCase;

final class ColorInspectorTest extends TestCase
{
    public function testLocalDeclarationsAreNotConfirmation(): void
    {
        $file = realpath(__DIR__.'/../files/sample.3gp');
        $service = new ColorInspector(ffmpeg: '/missing/ffmpeg');
        $quick = $service->inspect($file);
        self::assertSame('declared',$quick['status']);
        self::assertSame(1,$quick['facts']['stream']['index']);
        self::assertNull($quick['signal']);
        self::assertSame('codec.unsupported',$service->inspect($file,'full')['reason']);
    }

    public function testHistoricalSignalsAndStops(): void
    {
        $fixtures = __DIR__.'/../files/color';
        $dir = getenv('COLOR_VECTORS') ?: $fixtures;
        $hashes = [];
        foreach (file($fixtures.'/SHA256SUMS', FILE_IGNORE_NEW_LINES) as $line) {
            [$digest, $filename] = explode('  ', $line, 2);
            $hashes[$filename] = $digest;
        }
        foreach (['bare', 'chalk', 'conflict', 'dusk', 'dv8_1', 'ember', 'extra', 'icc', 'middle', 'missing', 'ten'] as $name) {
            $filename = $name.'.mp4';
            self::assertFileExists($dir.'/'.$filename);
            self::assertSame($hashes[$filename], hash_file('sha256', $dir.'/'.$filename), $filename);
        }
        $service = new ColorInspector();
        foreach (['ember'=>['PQ',10,'bt2020','smpte2084'], 'dusk'=>['HLG',10,'bt2020','arib-std-b67'],
            'chalk'=>['SDR',8,'bt709','bt709']] as $name=>[$signal,$depth,$primaries,$transfer]) {
            $file = realpath("$dir/$name.mp4");
            $hash = hash_file('sha256',$file);
            $quick = $service->inspect($file);
            self::assertSame('declared',$quick['status']);
            self::assertNull($quick['hdr10Signaling']);
            self::assertSame('not_requested',$quick['checks']['frames']);
            $r = $service->inspect($file,'full');
            self::assertSame('verified',$r['status'],json_encode($r));
            self::assertSame($signal,$r['signal']);
            self::assertSame($signal==='PQ',$r['hdr10Signaling']);
            self::assertSame(['passed'],array_values(array_unique($r['checks'])));
            $f = $r['facts'];
            self::assertSame(125,$f['frames']);
            self::assertSame($f['frames'],$f['packets']);
            self::assertSame($depth,$f['bitDepth']);
            self::assertSame($primaries,$f['stream']['color_primaries']);
            self::assertSame($transfer,$f['stream']['color_transfer']);
            self::assertSame($depth===10?'bt2020nc':'bt709',$f['stream']['color_space']);
            if ($signal==='PQ') {
                self::assertSame(['cll'=>1000,'fall'=>400],$f['metadata']['static']['light']);
                self::assertSame(10000000,$f['metadata']['static']['mastering']['max']);
                self::assertSame(125,$f['frameSide']['Mastering display metadata']);
                self::assertSame('tool.ffmpeg',(new ColorInspector(ffmpeg:'/missing/ffmpeg'))->inspect($file,'full')['reason']);
                self::assertSame($transfer,(new MediaInspector())->inspect($file)['streams'][0]['color_transfer']);
            }
            self::assertSame($hash,hash_file('sha256',$file));
        }
        foreach (['bare'=>'static.missing','conflict'=>'conflict','middle'=>'hdr10plus','dv8_1'=>'dolby.config',
            'extra'=>'tracks','ten'=>'pixel.unsupported','icc'=>'icc.unsupported','missing'=>'audio.duration'] as $name=>$reason) {
            $r = $service->inspect(realpath("$dir/$name.mp4"),'full');
            self::assertSame($reason,$r['reason'],$name);
            self::assertNull($r['signal']);
            self::assertNull($r['hdr10Signaling']);
            self::assertSame('stopped',$r['checks'][$r['stoppedAt']]);
            self::assertSame('not_run',$r['checks']['identity']);
        }
    }
}
