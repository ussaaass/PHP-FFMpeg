<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Exception\InvalidArgumentException;
use FFMpeg\Exception\RuntimeException;
use FFMpeg\FFMpeg;
use FFMpeg\Metadata\MetadataPolicy;
use FFMpeg\Metadata\MetadataSanitizer;
use FFMpeg\Metadata\RemuxPlan;
use FFMpeg\Metadata\RemuxVerifier;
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
        yield 'extra missing subtitle' => [['-map', '-0:3']];
        yield 'extra missing chapter' => [['-map_chapters', '-1']];
        yield 'extra same length muted audio' => [['-c:a:0', 'pcm_s16le', '-filter:a:0', 'volume=0']];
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

    private function coveredFlac(): string
    {
        $file = $this->root.'/art.flac';
        // Limit the cover at its source: an output frame cap can stop audio before the first FLAC packet.
        (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'sine=r=44100:d=1', '-f', 'lavfi', '-i', 'color=s=32x32:r=1:d=1',
            '-map', '0', '-map', '1', '-c:v', 'png', '-disposition:v', 'attached_pic', $file]))->mustRun();
        return $file;
    }

    private function flacPcm(string $file): string
    {
        return (new Process(['ffmpeg', '-v', 'error', '-xerror', '-i', $file, '-map', '0:a:0', '-f', 's16le', '-']))->mustRun()->getOutput();
    }

    public function testCoverAndPreservationOfTheAudioTrack(): void
    {
        $file = $this->coveredFlac();
        $streams = $this->probe($file)['streams'];
        self::assertSame(['flac', 'png'], array_column($streams, 'codec_name'));
        self::assertSame(1, $streams[1]['disposition']['attached_pic']);
        $pcm = $this->flacPcm($file);
        self::assertSame(44100 * 2, strlen($pcm));
        $service = new MetadataSanitizer();
        self::assertSame('unsupported', $service->inspect($file, MetadataPolicy::privacy()->withCovers('reject'))->jsonSerialize()['status']);
        $summary = $service->sanitize($file, $this->root.'/out.flac')->jsonSerialize();
        self::assertSame(1, $summary['dropped']['covers']);
        self::assertSame(['audio'], array_column($this->probe($this->root.'/out.flac')['streams'], 'codec_type'));
        self::assertTrue($pcm === $this->flacPcm($this->root.'/out.flac'));
    }

    public function testCoveredFlacRejectsInvalidOutputs(): void
    {
        $this->source = $this->coveredFlac();
        $target = $this->root.'/out.flac';
        $source = escapeshellarg($this->source);
        $this->refuse(new MetadataSanitizer($this->wrapper('cp '.$source.' "$last"')), $target, 'verify');
        $tagged = 'exec ffmpeg -v error -i '.$source.' -map 0:a -c copy -map_metadata -1 -fflags +bitexact -metadata title=PRIVATE "$last"';
        $this->refuse(new MetadataSanitizer($this->wrapper($tagged)), $target, 'verify');
        $truncated = 'ffmpeg "$@"; php -r '.escapeshellarg('ftruncate(fopen($argv[1], "r+"), filesize($argv[1]) - 1);').' "$last"';
        $this->refuse(new MetadataSanitizer($this->wrapper($truncated)), $target, 'verify');

        // Change only the staged packet report, preserving a valid digest shape and a decodable file.
        foreach (['s/|pts=0|/|pts=1|/', 's/data_hash=SHA256:[a-f0-9]*/data_hash=SHA256:'.str_repeat('0', 64).'/'] as $edit) {
            $probe = $this->wrapper('case "$*" in *-show_packets*media.flac) ffprobe "$@" | sed '.escapeshellarg($edit).';; *) exec ffprobe "$@";; esac');
            $this->refuse(new MetadataSanitizer('ffmpeg', $probe), $target, 'verify');
        }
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

    public function testV11CachedCleanProbeFromAnotherPath(): void
    {
        $this->fixture();
        $old = $this->root.'/old.mkv';
        (new MetadataSanitizer())->sanitize($this->source, $old);
        $cache = $this->root.'/cached.json';
        file_put_contents($cache, (new Process(['ffprobe', '-v', 'error', '-show_format', '-show_streams', '-show_programs',
            '-show_chapters', '-show_data_hash', 'sha256', '-of', 'json', $old]))->mustRun()->getOutput());
        $fake = $this->wrapper('case "$last" in */.f09-*) exec cat '.escapeshellarg($cache).';; *) exec ffprobe "$@";; esac');
        $this->refuse(new MetadataSanitizer('ffmpeg', $fake), $this->target, 'verify');
    }

    public static function languages(): iterable
    {
        foreach (['eng', 'jpn', 'zho', 'und', 'en-US', 'zh-CN', 'zh-Hans', 'zh-Hant', 'pt-BR'] as $code) {
            yield $code => [$code, true];
        }
        foreach (['eng-x-REVIEW-PRIVATE-12345678', 'en-x-device-12345678', 'EN-X-device', 'zzz', 'en--US',
            str_repeat('a', 80), 'en-a-unknown', 'en-u-ca-gregory'] as $code) {
            yield $code => [$code, false];
        }
    }

    /** @dataProvider languages */
    public function testLanguagePolicyAndMkvRoundTrip(string $code, bool $allowed): void
    {
        $policy = MetadataPolicy::privacy()->keepStreamTags(['language']);
        foreach (['audio', 'video', 'subtitle'] as $scope) {
            try {
                self::assertSame(['language' => $code], $policy->select($scope, ['LANGUAGE' => $code]));
                self::assertTrue($allowed);
            } catch (InvalidArgumentException $error) {
                self::assertFalse($allowed);
            }
        }
        $this->fixture();
        $file = $this->root.'/language.mkv';
        (new Process(['ffmpeg', '-v', 'error', '-i', $this->source, '-map', '0', '-c', 'copy', '-metadata:s', 'language='.$code, $file]))->mustRun();
        $this->source = $file;
        $read = fn ($path) => array_map(static fn ($s) => $s['tags']['language'] ?? null, $this->probe($path)['streams']);
        $visible = $read($file);
        if ($code === 'und') {
            self::assertContains($visible, [array_fill(0, 4, null), array_fill(0, 4, 'und')]);
        } else {
            self::assertSame(array_fill(0, 4, $code), $visible);
        }
        $service = new MetadataSanitizer();
        if (!$allowed) {
            self::assertSame('unsupported', $service->inspect($file)->jsonSerialize()['status']);
            $this->refuse($service, $this->target, 'plan');
        } else {
            self::assertTrue($service->sanitize($file, $this->target)->verified());
            self::assertSame($read($file), $read($this->target));
        }
    }

    public function testGeneratedCountsAndForgedTechnicalFields(): void
    {
        $this->fixture();
        $service = new MetadataSanitizer();
        foreach ([[0], [0, 1], [0, 0, 1, 2, 3, 3]] as $maps) {
            $source = $this->root.'/in'.count($maps).'.mkv';
            $target = $this->root.'/out'.count($maps).'.mkv';
            $args = ['ffmpeg', '-v', 'error', '-i', $this->source];
            foreach ($maps as $index) {
                array_push($args, '-map', '0:'.$index);
            }
            (new Process([...$args, '-c', 'copy', $source]))->mustRun();
            $policy = MetadataPolicy::privacy()->keepChapterTags(['title']);
            $summary = $service->sanitize($source, $target, $policy)->jsonSerialize();
            $input = $this->probe($source);
            $out = $this->probe($target);
            $total = 0;
            foreach ([$input['format'], ...$input['streams'], ...$input['chapters']] as $scope) {
                $total += count($scope['tags'] ?? []);
            }
            self::assertSame($total, $summary['inputTags']);
            $retained = 1 + count(array_intersect($maps, [1, 2]));
            self::assertSame($retained, $summary['retainedTags']);
            self::assertSame($total - $retained, $summary['excludedTags']);
            self::assertSame(['encoder' => 1, 'duration' => count($maps)], $summary['generated']);
            self::assertSame('PRIVATE_C', $out['chapters'][0]['tags']['title']);
        }
        $input['programs'] = $out['programs'] = [];
        $plan = new RemuxPlan($source, $input, $policy);
        self::assertSame($summary['generated'], RemuxVerifier::verify($plan, $out));
        foreach (['handler_name' => 'VideoHandler', 'vendor_id' => 'FFMP', 'major_brand' => 'isom',
            'compatible_brands' => 'isomiso2mp41', 'encoder' => 'Lavf', 'duration' => 'PRIVATE', 'language' => 'und'] as $key => $value) {
            $forged = $out;
            if (in_array($key, ['major_brand', 'compatible_brands'], true)) {
                $forged['format']['tags'][$key] = $value;
            } else {
                $forged['streams'][0]['tags'][$key === 'duration' ? 'DURATION' : $key] = $value;
            }
            try {
                RemuxVerifier::verify($plan, $forged);
                self::fail('Unexpected technical exception.');
            } catch (RuntimeException $error) {
                self::assertSame('Unexpected output tag.', $error->getMessage());
            }
        }
    }

    public function testDamagedHeaderTruncationAndEmptySource(): void
    {
        $this->fixture();
        $prefix = file_get_contents($this->source, false, null, 0, 16);
        foreach (['broken', $prefix, ''] as $bytes) {
            file_put_contents($this->source, $bytes);
            $this->refuse(new MetadataSanitizer(), $this->target, 'input');
        }
    }

    public function testGeneratedLanguageIsSeparateFromRetainedLanguage(): void
    {
        $this->fixture();
        $input = $this->probe($this->source);
        $input['programs'] = [];
        $input['format'] = ['format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'tags' => ['major_brand' => 'isom']];
        $input['chapters'] = [];
        $input['streams'] = array_slice($input['streams'], 0, 3);
        $plan = new RemuxPlan('fixture.mp4', $input, MetadataPolicy::privacy());
        $out = $input;
        foreach (['und', 'jpn', 'eng'] as $i => $language) {
            $out['streams'][$i]['tags'] = ['language' => $language, 'handler_name' => $i ? 'SoundHandler' : 'VideoHandler'];
        }
        self::assertSame(['major_brand' => 1, 'language' => 1, 'handler_name' => 3], RemuxVerifier::verify($plan, $out));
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

    public static function faults(): iterable
    {
        foreach (range(1, 15) as $n) {
            if ($n !== 12) {
                $case = sprintf('P%02d', $n);
                yield $case => [$case];
            }
        }
    }

    /** @dataProvider faults */
    public function testStagedOutputFault(string $case): void
    {
        $this->fixture();
        $other = $this->root.'/other.mkv';
        (new Process(['ffmpeg', '-v', 'error', '-i', $this->source, '-map', '0', '-c', 'copy', '-metadata', 'title=OTHER_PRIVATE', $other]))->mustRun();
        self::assertSame('OTHER_PRIVATE', $this->probe($other)['format']['tags']['title']);
        if ($case === 'P09') {
            (new Process(['ffmpeg', '-v', 'error', '-xerror', '-i', $other, '-f', 'null', '-']))->mustRun();
        }
        $files = [$this->source, $other];
        $hashes = static fn () => array_map(static fn ($p) => hash_file('sha256', $p), $files);
        $original = $hashes();
        file_put_contents($this->root.'/case.json', json_encode([$case, $this->source, $this->target, $other]));
        foreach (['mux', 'probe'] as $tool) {
            file_put_contents($this->root.'/'.$tool, '#!'.PHP_BINARY."\n".file_get_contents(dirname(__DIR__, 3).'/experiments/f09/inject.php'));
            chmod($this->root.'/'.$tool, 0700);
        }
        $service = new MetadataSanitizer($this->root.'/mux', $this->root.'/probe');
        try {
            $service->sanitize($this->source, $this->target);
            self::fail('Expected rejection.');
        } catch (RuntimeException $failure) {
            $stage = match ($case) {
                'P06', 'P11' => 'digestAfter',
                'P13' => 'publish',
                default => 'verify',
            };
            self::assertSame('Metadata sanitization failed: '.$stage.'.', $failure->getMessage());
        }
        [$phase, $before, $after, $link] = json_decode(file_get_contents($this->root.'/hit.json'), true);
        self::assertSame(match ($case) {
            'P01' => 'output', 'P02' => 'sourcePackets', 'P03', 'P14' => 'outputPackets', default => 'decode',
        }, $phase);
        self::assertSame($case === 'P07', $link);
        if (in_array($case, ['P05', 'P06', 'P11'], true)) {
            self::assertSame($before[1], $after[1]);
            self::assertSame($case !== 'P05', $before[0] === $after[0]);
            self::assertNotSame($before[2], $after[2]);
        } elseif ($case === 'P10') {
            self::assertLessThan($before[1], $after[1]);
        } elseif (!in_array($case, ['P13', 'P14'], true)) {
            self::assertSame($original[in_array($case, ['P09', 'P15'], true) ? 1 : 0], $after[2]);
        }
        if ($case === 'P08' || $case === 'P15') {
            self::assertSame(fileinode($case === 'P08' ? $this->source : $other), $after[0]);
        }
        self::assertSame($original, $hashes());
        self::assertSame([], glob($this->root.'/.f09-*'));
        self::assertSame($case === 'P13' ? hash('sha256', 'winner') : null,
            file_exists($this->target) ? hash_file('sha256', $this->target) : null);
    }

    public function testP12TwoWorkersCannotReplaceTheWinner(): void
    {
        $this->fixture();
        $original = hash_file('sha256', $this->source);
        $code = 'require $argv[1]; try { $r=(new FFMpeg\\Metadata\\MetadataSanitizer())->sanitize($argv[2], $argv[3]);
            if ($r->verified()) echo hash_file("sha256", $argv[3]); } catch (Throwable $e) { echo $e->getMessage(); exit(1); }';
        $a = new Process([PHP_BINARY, '-r', $code, dirname(__DIR__, 3).'/vendor/autoload.php', $this->source, $this->target]);
        $b = clone $a;
        $a->start();
        $b->start();
        $codes = [$a->wait(), $b->wait()];
        sort($codes);
        self::assertSame(0, $codes[0]);
        self::assertNotSame(0, $codes[1]);
        $winner = $a->isSuccessful() ? $a : $b;
        $loser = $winner === $a ? $b : $a;
        self::assertSame(hash_file('sha256', $this->target), $winner->getOutput());
        self::assertMatchesRegularExpression('/^Metadata sanitization failed: (stage|publish)\.$/', $loser->getOutput());
        self::assertSame($original, hash_file('sha256', $this->source));
        self::assertCount(4, $this->probe($this->target)['streams']);
        self::assertSame([], glob($this->root.'/.f09-*'));
    }
}
