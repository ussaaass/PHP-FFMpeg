<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Exception\InvalidArgumentException;
use FFMpeg\Exception\RuntimeException;
use FFMpeg\FFMpeg;
use FFMpeg\Metadata\MetadataPolicy;
use FFMpeg\Metadata\MetadataSanitizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class MetadataSanitizerTest extends TestCase
{
    private string $root;
    private string $source;
    private string $target;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/f09-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->source = $this->root.'/PRIVATE filename 中文 ;$.mkv';
        $this->target = $this->root.'/new 文件.mkv';
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->root) as $item) {
            unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    private function fixture(): void
    {
        file_put_contents($this->root.'/c.txt', ";FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=1000\ntitle=PRIVATE_C\n");
        file_put_contents($this->root.'/s.srt', "1\n00:00:00,000 --> 00:00:00,500\nVISIBLE\n");
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=d=1:s=96x64:r=10',
            '-f', 'lavfi', '-i', 'sine=d=1', '-i', $this->root.'/s.srt', '-i', $this->root.'/c.txt',
            '-map', '0', '-map', '1', '-map', '1', '-map', '2', '-map_chapters', '3', '-c:v', 'libx264',
            '-c:a', 'pcm_s16le', '-c:s', 'srt', '-color_primaries', 'bt709', '-color_trc', 'bt709', '-colorspace', 'bt709', '-metadata', 'title=PRIVATE_FMT',
            '-metadata', 'PRIVATE_KEY=PRIVATE_VALUE', '-metadata:s:v', 'title=PRIVATE_V', '-metadata:s:a:0', 'title=PRIVATE_A',
            '-metadata:s:a:0', 'language=jpn', '-metadata:s:a:1', 'language=eng', '-metadata:s:s', 'title=PRIVATE_S',
            '-disposition:a:0', 'default', '-disposition:a:1', '0', '-disposition:s:0', 'forced', $this->source]))->mustRun();
    }

    private function probe(string $file): array
    {
        $cmd = new Process(['ffprobe', '-v', 'error', '-show_streams', '-show_chapters', '-show_format', '-of', 'json', $file]);

        return json_decode($cmd->mustRun()->getOutput(), true, 32, JSON_THROW_ON_ERROR);
    }

    public function testRealPrivacyAndScopeIsolation(): void
    {
        $this->fixture();
        $before = $this->probe($this->source);
        foreach (['PRIVATE_FMT', 'PRIVATE_KEY', 'PRIVATE_A', 'PRIVATE_V', 'PRIVATE_S', 'PRIVATE_C'] as $token) {
            self::assertStringContainsString($token, json_encode($before));
        }
        $video = FFMpeg::create()->open($this->source);
        $plan = $video->inspectMetadata();
        self::assertFalse($plan->verified());
        self::assertSame('planned', $plan->jsonSerialize()['status']);
        $report = $video->sanitizeMetadata($this->target);
        self::assertTrue($report->verified());
        self::assertStringNotContainsString('PRIVATE', json_encode([$plan, $report]));
        self::assertStringNotContainsString($this->root, json_encode($report));
        self::assertStringNotContainsString('PRIVATE', file_get_contents($this->target));
        $after = $this->probe($this->target);
        self::assertSame(['jpn', 'eng'], [$after['streams'][1]['tags']['language'], $after['streams'][2]['tags']['language']]);
        self::assertSame(1, $after['streams'][3]['disposition']['forced']);
        self::assertSame('bt709', $after['streams'][0]['color_space']);
        self::assertSame($before['chapters'][0]['end'], $after['chapters'][0]['end']);
        $policy = MetadataPolicy::privacy()->keepFormatTags(['TITLE'])->keepStreamTags(['title'], 'audio')->keepChapterTags(['title']);
        $video->sanitizeMetadata($this->root.'/kept.mkv', $policy);
        $kept = $this->probe($this->root.'/kept.mkv');
        self::assertSame('PRIVATE_FMT', $kept['format']['tags']['title']);
        self::assertSame('PRIVATE_A', $kept['streams'][1]['tags']['title']);
        self::assertSame('PRIVATE_C', $kept['chapters'][0]['tags']['title']);
        self::assertArrayNotHasKey('title', $kept['streams'][0]['tags']);
        $video->sanitizeMetadata($this->root.'/none.mkv', $policy->withChapters(MetadataPolicy::DROP));
        self::assertSame([], $this->probe($this->root.'/none.mkv')['chapters']);
    }

    public function testAudioApiAndLiteralUnicode(): void
    {
        $source = $this->root.'/audio.flac';
        $title = "中文 日本語 ' \" : = \n$(echo PRIVATE)";
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'sine=d=1', '-metadata', 'title='.$title, $source]))->mustRun();
        $audio = FFMpeg::create()->open($source);
        self::assertTrue($audio->sanitizeMetadata($this->root.'/clean.flac', MetadataPolicy::privacy()->keepFormatTags(['title']))->verified());
        self::assertSame($title, $this->probe($this->root.'/clean.flac')['format']['tags']['title']);
    }

    public function testPlanIsImmutableAndExact(): void
    {
        $p = MetadataPolicy::privacy();
        $q = $p->keepFormatTags(['Title', 'title'])->keepStreamTags(['model'], 'video');
        $tags = ['TITLE' => 'a', 'title-eng' => 'b', 'private.title' => 'c', 'MODEL' => 'd'];
        self::assertSame([], $p->select('format', $tags));
        self::assertSame(['title' => 'a'], $q->select('format', $tags));
        self::assertSame(['model' => 'd'], $q->select('video', $tags));
        self::assertSame([], $q->select('audio', $tags));
        foreach (['', ' ', '-i', 'a=b', 'a:b', "a\n", "\xff", '键', str_repeat('x', 129), 'encoder', 'handler_name'] as $key) {
            try {
                $p->keepFormatTags([$key]);
                self::fail('Invalid name accepted.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('Invalid or reserved metadata key.', $error->getMessage());
            }
        }
        foreach ([['Title' => 'a', 'title' => 'b'], ['title' => ''], ['title' => "a\0"], ['title' => "\xff"], ['title' => str_repeat('x', 4097)]] as $fields) {
            try {
                $q->select('format', $fields);
                self::fail('Invalid value accepted.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('Ambiguous or invalid retained field.', $error->getMessage());
            }
        }
    }

    private function refuse(MetadataSanitizer $service, string $target, string $stage): void
    {
        $hash = hash_file('sha256', $this->source);
        $existing = is_file($target) ? hash_file('sha256', $target) : null;
        try {
            $service->sanitize($this->source, $target);
            self::fail('Unexpected publication.');
        } catch (RuntimeException $error) {
            self::assertSame('Metadata sanitization failed: '.$stage.'.', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertSame($hash, hash_file('sha256', $this->source));
            self::assertSame($existing, is_file($target) ? hash_file('sha256', $target) : null);
            self::assertSame([], glob($this->root.'/.f09-*'));
        }
    }

    public function testAliasesAndConflicts(): void
    {
        $this->fixture();
        $service = new MetadataSanitizer();
        symlink($this->source, $this->root.'/soft.mkv');
        link($this->source, $this->root.'/hard.mkv');
        file_put_contents($this->target, 'winner');
        foreach ([$this->source, $this->root.'/soft.mkv', $this->root.'/hard.mkv', $this->target, $this->root.'/missing/out.mkv', $this->root.'/other.mp4'] as $path) {
            $this->refuse($service, $path, 'stage');
        }
    }

    private function wrapper(string $body): string
    {
        $file = $this->root.'/binary';
        file_put_contents($file, "#!/bin/sh\nset -eu\nfor last do :; done\n".$body."\n");
        chmod($file, 0700);

        return $file;
    }

    public function testProcessFailuresAndRedaction(): void
    {
        $this->fixture();
        $this->refuse(new MetadataSanitizer('ffmpeg', $this->wrapper('echo PRIVATE >&2; exit 9')), $this->target, 'input');
        $this->refuse(new MetadataSanitizer($this->wrapper('echo PRIVATE >&2; exit 4')), $this->target, 'remux');
        $this->refuse(new MetadataSanitizer($this->wrapper('touch "$last"')), $this->target, 'remux');
        $this->refuse(new MetadataSanitizer($this->wrapper('printf PRIVATE > "$last"')), $this->target, 'probeOutput');
        $this->refuse(new MetadataSanitizer($this->wrapper('exec sleep 20'), 'ffprobe', 1), $this->target, 'remux');
    }

    public static function changes(): iterable
    {
        yield 'V01 format' => [['-metadata', 'title=PRIVATE_V01']];
        yield 'V02 stream' => [['-metadata:s:1', 'title=PRIVATE_V02']];
        yield 'V03 chapter' => [['-metadata:c:0', 'title=PRIVATE_V03']];
        yield 'V05 lost audio' => [['-map', '-0:2']];
        yield 'V06 language' => [['-metadata:s:1', 'language=fra']];
        yield 'V07 disposition' => [['-disposition:1', '0', '-disposition:2', 'default']];
        yield 'V11 missing subtitle' => [['-map', '-0:3']];
        yield 'V12 missing chapter' => [['-map_chapters', '-1']];
        yield 'V13 same length muted audio' => [['-c:a:0', 'pcm_s16le', '-filter:a:0', 'volume=0']];
        yield 'V14 short readable file' => [['-t', '0.3']];
        yield 'V15 forged encoder' => [['-metadata:s:a:0', 'encoder=PRIVATE_V15']];
    }

    /** @dataProvider changes */
    public function testRejectsSubstitutedRemux(array $change): void
    {
        $this->fixture();
        $other = $this->root.'/wrong.mkv';
        (new Process(['ffmpeg', '-v', 'error', '-i', $this->source, '-map', '0', '-c', 'copy', '-map_metadata', '-1',
            '-map_metadata:s', '-1', '-map_metadata:c', '-1', '-metadata:s:1', 'language=jpn', '-metadata:s:2', 'language=eng',
            '-fflags', '+bitexact', ...$change, $other]))->mustRun();
        self::assertNotEmpty($this->probe($other)['streams']);
        $fake = $this->wrapper('cp '.escapeshellarg($other).' "$last"');
        $this->refuse(new MetadataSanitizer($fake), $this->target, 'verify');
    }

    public function testAssetsAndSubtitleDependency(): void
    {
        $this->fixture();
        $attachment = $this->root.'/PRIVATE.bin';
        file_put_contents($attachment, 'PRIVATE_BINARY');
        $file = $this->root.'/asset.mkv';
        (new Process(['ffmpeg', '-v', 'error', '-i', $this->source, '-map', '0', '-c', 'copy', '-attach', $attachment,
            '-metadata:s:t', 'mimetype=application/octet-stream', $file]))->mustRun();
        self::assertSame('attachment', $this->probe($file)['streams'][4]['codec_type']);
        $service = new MetadataSanitizer();
        self::assertSame('unsupported', $service->inspect($file, MetadataPolicy::privacy()->withAttachments('reject'))->jsonSerialize()['status']);
        $summary = $service->sanitize($file, $this->target)->jsonSerialize();
        self::assertSame(1, $summary['dropped']['attachments']);
        self::assertCount(4, $this->probe($this->target)['streams']);
        self::assertStringNotContainsString('PRIVATE', file_get_contents($this->target));
        $ass = $this->root.'/style.mkv';
        (new Process(['ffmpeg', '-v', 'error', '-i', $file, '-map', '0', '-c', 'copy', '-c:s', 'ass', $ass]))->mustRun();
        self::assertSame('unsupported', $service->inspect($ass)->jsonSerialize()['status']);
    }

    public function testCoverAndPreservationOfTheAudioTrack(): void
    {
        $file = $this->root.'/art.flac';
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'sine=d=1', '-f', 'lavfi', '-i', 'color=s=32x32:d=0.1',
            '-map', '0', '-map', '1', '-c:v', 'png', '-frames:v', '1', '-disposition:v', 'attached_pic', $file]))->mustRun();
        self::assertSame(1, $this->probe($file)['streams'][1]['disposition']['attached_pic']);
        $service = new MetadataSanitizer();
        self::assertSame('unsupported', $service->inspect($file, MetadataPolicy::privacy()->withCovers('reject'))->jsonSerialize()['status']);
        $summary = $service->sanitize($file, $this->root.'/out.flac')->jsonSerialize();
        self::assertSame(1, $summary['dropped']['covers']);
        self::assertSame(['audio'], array_column($this->probe($this->root.'/out.flac')['streams'], 'codec_type'));
    }

    public function testFreshOutputProbeBypassesOldMetadataAndDetectsLateDamage(): void
    {
        $this->fixture();
        $stale = $this->root.'/stale.mkv';
        copy($this->source, $stale);
        $this->refuse(new MetadataSanitizer('ffmpeg', $this->wrapper('case "$last" in */.f09-*) cp '.escapeshellarg($stale).' "$last";; esac; exec ffprobe "$@"')), $this->target, 'verify');
        $probe = $this->wrapper('case "$last" in */.f09-*) ffprobe "$@"; printf PRIVATE > "$last";; *) exec ffprobe "$@";; esac');
        $this->refuse(new MetadataSanitizer('ffmpeg', $probe), $this->target, 'verify');
        $this->refuse(new MetadataSanitizer('ffmpeg', $this->wrapper('head -c 2200000 /dev/zero')), $this->target, 'input');
    }

    public function testNoPublicationAfterMatrixColorAssetOrDataMutation(): void
    {
        $this->fixture();
        $this->source = $this->root.'/base.mp4';
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=s=96x64:d=1', '-c:v', 'libx264',
            '-metadata', 'title=PRIVATE', '-colorspace', 'bt709', $this->source]))->mustRun();
        $this->target = $this->root.'/out.mp4';
        $cover = $this->root.'/cover.png';
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'color=s=48x48', '-frames:v', '1', $cover]))->mustRun();
        $modern = str_contains((new Process(['ffmpeg', '-h', 'full']))->mustRun()->getOutput(), '-display_rotation');
        $cases = [
            'V04' => $modern ? [] : ['-metadata:s:v', 'rotate=90'],
            'V08' => ['-bsf:v', 'h264_metadata=colour_primaries=6:transfer_characteristics=6:matrix_coefficients=6'],
            'V09' => ['-map', '1:v', '-disposition:v:1', 'attached_pic'],
            'V10' => ['-timecode', '01:02:03:04'],
        ];
        foreach ($cases as $label => $options) {
            $path = $this->root.'/'.$label.'.mp4';
            $matrix = $label === 'V04' && $modern ? ['-display_rotation', '90'] : [];
            (new Process(['ffmpeg', '-v', 'error', ...$matrix, '-i', $this->source, '-i', $cover, '-map', '0:v', '-map_metadata', '-1',
                '-map_metadata:s', '-1', '-c', 'copy', ...$options, $path]))->mustRun();
            $streams = $this->probe($path)['streams'];
            $changed = match ($label) {
                'V04' => abs((int) ($streams[0]['side_data_list'][0]['rotation'] ?? $streams[0]['tags']['rotate'] ?? 0)) === 90,
                'V08' => ($streams[0]['color_space'] ?? '') !== 'bt709',
                'V09' => $streams[1]['disposition']['attached_pic'] === 1,
                'V10' => $streams[1]['codec_type'] === 'data',
            };
            self::assertTrue($changed, $label);
            $this->refuse(new MetadataSanitizer($this->wrapper('cp '.escapeshellarg($path).' "$last"')), $this->target, 'verify');
        }
    }

    public function testTwoWorkersCannotReplaceTheWinner(): void
    {
        $this->fixture();
        $code = 'require $argv[1]; (new FFMpeg\\Metadata\\MetadataSanitizer())->sanitize($argv[2], $argv[3]);';
        $a = new Process([PHP_BINARY, '-r', $code, dirname(__DIR__, 3).'/vendor/autoload.php', $this->source, $this->target]);
        $b = clone $a;
        $a->start();
        $b->start();
        $codes = [$a->wait(), $b->wait()];
        sort($codes);
        self::assertSame(0, $codes[0]);
        self::assertNotSame(0, $codes[1]);
        self::assertCount(4, $this->probe($this->target)['streams']);
        self::assertSame([], glob($this->root.'/.f09-*'));
    }
}
