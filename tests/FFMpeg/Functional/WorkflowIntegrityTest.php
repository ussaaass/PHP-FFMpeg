<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use FFMpeg\Format\Hls\Workflow\WorkflowCheckpoint;
use FFMpeg\Storage\AssetManifest;

final class WorkflowIntegrityTest extends TestCase
{
    /** @dataProvider truncatedRenditions */
    public function testSuccessfulTruncatedEncoderIsRejected(string $ladder, string $truncate, array $retained, string $format = ''): void
    {
        $root = sys_get_temp_dir().'/f24-integrity-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root.'/private', 0700);
        try {
            $source = ['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25'];
            if ($format !== '') array_push($source, '-f', 'lavfi', '-i', 'sine=sample_rate=44100', '-c:a', 'aac');
            (new Process(array_merge($source, ['-t', '3', '-c:v', 'libx264', '-movflags', '+faststart', $root.'/input.mp4'])))->mustRun();
            $scripts = dirname(__DIR__, 3).'/experiments/f24';
            $wrapper = $root.'/encoder';
            copy($scripts.'/integrity-encoder.sh', $wrapper);
            chmod($wrapper, 0700);
            $key = bin2hex(random_bytes(32));
            $process = static fn (string $action, string $fault) => new Process([PHP_BINARY, $scripts.'/recovery.php', $root, $action], null, [
                'F24_KEY' => $key, 'F24_ENCODER' => $wrapper, 'F24_LADDER' => $ladder,
                'F24_TRUNCATE' => $fault, 'F24_LIMIT' => '1', 'F24_EVENTS' => 'yes',
                'F24_FAULT' => $format,
            ]);
            $start = $process('start', $truncate);
            $exit = $start->run();
            $result = json_decode($start->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            $events = array_map(static fn ($line) => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
                explode("\n", trim($start->getErrorOutput())));
            $terminal = end($events);
            self::assertSame(1, $exit, json_encode($result));
            self::assertSame('failed', $result['status']);
            self::assertSame('validate:'.($truncate === 'all' ? 'low' : $truncate), $result['stage']);
            self::assertSame('failed', $result['report']['status']);
            self::assertStringEndsWith('WorkflowMediaCoverageException', $result['error']);
            self::assertArrayNotHasKey('artifacts', $result['report']);
            self::assertSame('failed', $terminal['status']);
            self::assertNull($terminal['etaSeconds']);
            self::assertLessThan(100, max(array_column($events, 'percent')));
            self::assertNotContains('publishing', array_column($events, 'status'));
            self::assertNotContains('completed', array_column($events, 'status'));
            self::assertDirectoryDoesNotExist($root.'/published');
            $status = json_decode($process('status', '')->mustRun()->getOutput(), true, 64, JSON_THROW_ON_ERROR);
            self::assertSame(array_map(static fn ($id) => 'v'.$id, $retained), array_keys($status['tracks']));
            $resume = $process('resume', '')->mustRun();
            self::assertSame($retained, json_decode($resume->getOutput(), true, 32, JSON_THROW_ON_ERROR)['reused']);
            foreach ($retained as $id) {
                self::assertStringNotContainsString('encode:'.$id, $resume->getErrorOutput());
                foreach ($status['tracks']['v'.$id]['inventory']['files'] as $file) {
                    self::assertSame($file['sha256'], hash_file('sha256', $root.'/published/'.$file['path']));
                }
            }
        } finally {
            $this->removeFixture($root);
        }
    }

    /** @dataProvider validationStops */
    public function testValidationProcessRespectsControlAndJobLock(string $stop, string $reason): void
    {
        $root = sys_get_temp_dir().'/f24-integrity-control-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root.'/private', 0700);
        $worker = null;
        try {
            (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
                '-t', '2.04', '-c:v', 'libx264', '-movflags', '+faststart', $root.'/input.mp4']))->mustRun();
            $probe = $root.'/probe';
            file_put_contents($probe, <<<'SH'
#!/bin/sh
if [ "$F24_BLOCK_PROBE" = yes ]; then
    case "$*" in
        *frame=media_type*'/vlow/index.m3u8')
            printf '%s\n' "$$" > "$F24_READY"
            exec sleep 30
            ;;
    esac
fi
exec ffprobe "$@"
SH
            );
            chmod($probe, 0700);
            $entry = dirname(__DIR__, 3).'/experiments/f24/recovery.php';
            $key = bin2hex(random_bytes(32));
            $call = static fn ($mode, $env = []) => new Process([PHP_BINARY, $entry, $root, $mode], null, $env + [
                'F24_KEY' => $key, 'F24_LADDER' => 'one', 'F24_PROBE' => $probe, 'F24_EVENTS' => 'yes', 'F24_READY' => $root.'/ready',
            ]);
            $worker = $call('start', ['F24_BLOCK_PROBE' => 'yes', 'F24_STAGE_TIMEOUT' => $stop === 'timed_out' ? '3' : false]);
            $worker->start();
            $until = microtime(true) + 10;
            while ($worker->isRunning() && !is_file($root.'/ready') && microtime(true) < $until) {
                clearstatcache();
                usleep(10000);
            }
            self::assertFileExists($root.'/ready');
            if ($stop === 'cancelled') {
                foreach (['cleanup', 'abandon'] as $mode) self::assertNotSame(0, $call($mode)->run());
                touch($root.'/cancel');
            }
            self::assertSame(1, $worker->wait());
            $result = json_decode($worker->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            self::assertSame('validate:low', $result['stage']);
            self::assertSame($stop, $result['status']);
            self::assertSame('failed', $result['report']['status']);
            $events = array_map(static fn ($line) => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
                explode("\n", trim($worker->getErrorOutput())));
            self::assertSame([$stop], array_values(array_diff(array_column($events, 'status'), ['running'])));
            self::assertSame($reason, end($events)['reason']);
            self::assertNull(end($events)['etaSeconds']);
            self::assertDirectoryDoesNotExist($root.'/published');
            if (function_exists('posix_kill')) self::assertFalse(posix_kill((int) file_get_contents($root.'/ready'), 0));
            if ($stop === 'cancelled') unlink($root.'/cancel');
            $call('resume')->mustRun();
            self::assertFileExists($root.'/published/vlow/segment_00001.m4s');
        } finally {
            if ($worker?->isRunning()) {
                touch($root.'/cancel');
                $worker->wait();
            }
            $this->removeFixture($root);
        }
    }

    private function removeFixture(string $root): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file->isDir()) rmdir($file->getPathname());
            else unlink($file->getPathname());
        }
        rmdir($root);
    }

    public static function validationStops(): array
    {
        return [['cancelled', 'cancel'], ['timed_out', 'stage_timeout']];
    }

    public function testShortSilentAndNonzeroStartMediaPublishCompletely(): void
    {
        $root = sys_get_temp_dir().'/f24-integrity-valid-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        try {
            foreach (['short' => 12, 'offset' => 101] as $name => $frames) {
                $dir = $root.'/'.$name;
                mkdir($dir, 0700);
                mkdir($dir.'/private', 0700);
                $args = ['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25'];
                if ($name === 'offset') {
                    array_push($args, '-f', 'lavfi', '-i', 'sine=sample_rate=44100', '-c:a', 'aac', '-output_ts_offset', '0.72');
                }
                array_push($args, '-t', (string) ($frames / 25), '-c:v', 'libx264', '-movflags', '+faststart', $dir.'/input.mp4');
                (new Process($args))->mustRun();
                $entry = dirname(__DIR__, 3).'/experiments/f24/recovery.php';
                $key = bin2hex(random_bytes(32));
                $start = new Process([PHP_BINARY, $entry, $dir, 'start'], null,
                    ['F24_KEY' => $key, 'F24_LADDER' => 'one']);
                self::assertSame(0, $start->run(), $start->getOutput());
                $checkpoint = new WorkflowCheckpoint($dir.'/private', 'demo', $key);
                $asset = AssetManifest::fromWorkflow(realpath($dir.'/published'), $checkpoint, 'demo', $name);
                $coverage = $asset->body()['coverage'];
                self::assertSame('f24-coverage/1', $coverage['schema']);
                self::assertSame(hash_file('sha256', $dir.'/input.mp4'), $coverage['source']);
                self::assertSame($frames, $coverage['video']['frames']);
                self::assertSame($frames, $coverage['tracks']['vlow']['video']['frames']);
                if ($name === 'short') {
                    self::assertNull($coverage['audio']);
                } else {
                    self::assertGreaterThan(0, $coverage['video']['first']);
                    self::assertGreaterThan(0, $coverage['audio']['samples']);
                }
                $sealed = $asset->seal($key);
                $checkpoint->cleanup();
                self::assertSame($asset->body(), AssetManifest::restore($sealed, $key)->body());
                $playlist = $dir.'/published/vlow/index.m3u8';
                self::assertStringContainsString($name === 'short' ? '#EXT-X-TARGETDURATION:1' : '#EXTINF:0.040000,', file_get_contents($playlist));
                $probe = new Process(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-count_frames', '-show_entries',
                    'stream=nb_read_frames', '-of', 'json', $playlist]);
                $probeOutput = json_decode($probe->mustRun()->getOutput(), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame([['nb_read_frames' => (string) $frames]], $probeOutput['streams'] ?? null);
                self::assertSame(0, (new Process(['ffmpeg', '-v', 'error', '-xerror', '-i', $playlist, '-f', 'null', '-']))->run());
            }
        } finally {
            $this->removeFixture($root);
        }
    }

    public static function truncatedRenditions(): array
    {
        return [
            'single' => ['one', 'all', []],
            'all' => ['three', 'all', []],
            'first' => ['three', 'low', []],
            'second' => ['three', 'mid', ['low']],
            'third' => ['three', 'high', ['low', 'mid']],
            'audio truncated' => ['three', 'all', [], 'audio'],
            'video only truncated' => ['one', 'all', [], 'video'],
            'missing audio' => ['one', 'all', [], 'no-audio'],
            'audio starts late' => ['one', 'all', [], 'audio-offset'],
            'audio ends late' => ['one', 'all', [], 'audio-extra'],
            'audio gap' => ['one', 'all', [], 'audio-gap'],
            'video extended' => ['one', 'all', [], 'video-extra'],
            'video gap' => ['one', 'all', [], 'video-gap'],
        ];
    }
}
