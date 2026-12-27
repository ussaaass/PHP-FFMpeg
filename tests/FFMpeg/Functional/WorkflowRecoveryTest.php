<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\{ExecutableFinder, Process};

final class WorkflowRecoveryTest extends TestCase
{
    public function testPublicationWindowsAndCompetingWriters(): void
    {
        $root = sys_get_temp_dir().'/f24-publication-'.bin2hex(random_bytes(10));
        $entry = dirname(__DIR__, 3).'/experiments/f24/recovery.php';
        mkdir($root, 0700);
        $key = bin2hex(random_bytes(32));
        $worker = null;
        try {
            (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
                '-t', '3', '-c:v', 'libx264', '-movflags', '+faststart', $root.'/source.mp4']))->mustRun();
            foreach (['publish_prepare', 'publish', 'published', 'write'] as $boundary) {
                $dir = $root.'/'.$boundary;
                mkdir($dir, 0700);
                mkdir($dir.'/private', 0700);
                copy($root.'/source.mp4', $dir.'/input.mp4');
                $process = static fn ($mode, $env = []) => new Process([PHP_BINARY, $entry, $dir, $mode], null,
                    $env + ['F24_KEY' => $key, 'F24_BREAK' => false, 'F24_HOLD' => false]);
                if ($boundary === 'publish_prepare') {
                    $expired = $process('start', ['F24_EXPIRE_PREPARE' => 'yes', 'F24_EVENTS' => 'yes']);
                    self::assertSame(1, $expired->run());
                    $events = array_map(static fn ($line) => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
                        explode("\n", trim($expired->getErrorOutput())));
                    $terminal = end($events);
                    self::assertSame('timed_out', $terminal['status']);
                    self::assertSame('stage_timeout', $terminal['reason']);
                    self::assertSame('publish_prepare', $terminal['stage']);
                    self::assertNull($terminal['etaSeconds']);
                    self::assertLessThan(100.0, $terminal['percent']);
                    self::assertDirectoryDoesNotExist($dir.'/published');
                    $resume = $process('resume', ['F24_EVENTS' => 'yes']);
                    $resume->mustRun();
                    self::assertSame(['low', 'high'], json_decode($resume->getOutput(), true, 32, JSON_THROW_ON_ERROR)['reused']);
                    self::assertStringNotContainsString('encode:', $resume->getErrorOutput());
                    continue;
                }
                $snapshot = static fn () => json_decode($process('status')->mustRun()->getOutput(), true, 32, JSON_THROW_ON_ERROR);
                if ($boundary === 'write') {
                    $write = $process('start', ['F24_BREAK' => 'published', 'F24_WRITE_FAILURE' => 'yes']);
                    self::assertSame(74, $write->run());
                    $failure = json_decode($write->getOutput(), true, 32, JSON_THROW_ON_ERROR);
                    self::assertSame(\RuntimeException::class, $failure['error']);
                    self::assertSame('failed', $failure['report']['status']);
                    self::assertSame('publish', $failure['report']['failure']['stage']);
                    self::assertArrayNotHasKey('artifacts', $failure['report']);
                } else {
                    self::assertSame(73, $process('start', ['F24_BREAK' => $boundary])->run());
                }
                $before = $snapshot();
                self::assertSame('publishing', $before['status']);
                $target = $dir.'/published';
                self::assertSame($boundary !== 'publish', is_dir($target));
                if ($boundary === 'publish') {
                    mkdir($target);
                    self::assertSame(1, $process('resume')->run());
                    self::assertSame($before, $snapshot());
                    self::assertSame(['.', '..'], scandir($target));
                    rmdir($target);
                    $worker = $process('resume', ['F24_BREAK' => 'published', 'F24_HOLD' => 'yes']);
                    $worker->start();
                    $until = microtime(true) + 12;
                    while (!is_file($dir.'/ready') && $worker->isRunning() && microtime(true) < $until) {
                        clearstatcache();
                        usleep(10000);
                    }
                    self::assertFileExists($dir.'/ready');
                    self::assertSame(1, $process('resume')->run());
                    self::assertSame(1, $process('start', ['F24_JOB' => 'other'])->run());
                    self::assertCount(1, glob($dir.'/private/*'));
                    touch($dir.'/release');
                    self::assertSame(73, $worker->wait());
                }
                $master = $target.'/master.m3u8';
                $inode = fileinode($target);
                $bytes = file_get_contents($master);
                file_put_contents($master, $bytes.'x');
                self::assertSame(1, $process('resume')->run());
                self::assertSame('publishing', $snapshot()['status']);
                self::assertSame($bytes.'x', file_get_contents($master));
                file_put_contents($master, $bytes);
                $fragment = $target.'/vlow/segment_00000.m4s';
                rename($fragment, $dir.'/saved');
                self::assertSame(1, $process('resume')->run());
                rename($dir.'/saved', $fragment);
                $resume = $process('resume', ['F24_EVENTS' => 'yes']);
                self::assertSame(0, $resume->run(), $resume->getOutput());
                $report = json_decode($resume->getOutput(), true, 32, JSON_THROW_ON_ERROR)['report'];
                self::assertSame('success', $report['status']);
                self::assertSame(['prepare', 'publish'], array_keys($report['elapsedMs']));
                self::assertStringNotContainsString($dir, json_encode($report));
                self::assertStringNotContainsString('encode:', $resume->getErrorOutput());
                $after = $snapshot();
                self::assertSame('completed', $after['status']);
                self::assertSame($before['run'], $after['run']);
                self::assertSame($before['attempt'], $after['attempt']);
                self::assertSame($inode, fileinode($target));
                self::assertSame(1, $process('resume')->run());
                self::assertSame($after, $snapshot());
                rename($target, $dir.'/away');
                self::assertSame(1, $process('resume')->run());
                self::assertDirectoryDoesNotExist($target);
            }
        } finally {
            if ($worker && $worker->isRunning()) $worker->stop();
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }

    public function testRecoveryInFreshProcess(): void
    {
        if (PHP_OS_FAMILY === 'Windows') self::markTestSkipped('Local POSIX fixture.');
        $root = sys_get_temp_dir().'/f24-'.bin2hex(random_bytes(10));
        $experiment = dirname(__DIR__, 3).'/experiments/f24';
        mkdir($root, 0700);
        try {
            mkdir($root.'/private', 0700);
            mkdir($root.'/bin', 0700);
            copy($experiment.'/fault.py', $root.'/bin/ffmpeg');
            chmod($root.'/bin/ffmpeg', 0700);
            (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=640x360:rate=25', '-f', 'lavfi', '-i',
                'sine=frequency=440', '-t', '5', '-c:v', 'libx264', '-c:a', 'aac', '-movflags', '+faststart', $root.'/input.mp4']))->mustRun();
            $env = ['PATH' => $root.'/bin:'.getenv('PATH'), 'F24_KEY' => bin2hex(random_bytes(32)),
                'F24_REAL' => (new ExecutableFinder())->find('ffmpeg'), 'F24_TRACE' => $root.'/trace'];
            $run = static function (string $mode, int $code) use ($root, $env, $experiment): array {
                $proc = new Process([PHP_BINARY, $experiment.'/recovery.php', $root, $mode], null,
                    ['F24_FAIL' => $mode === 'start' ? 'yes' : 'no'] + $env);
                self::assertSame($code, $proc->run(), $proc->getErrorOutput().$proc->getOutput());
                self::assertStringNotContainsString($root, $proc->getOutput());
                return json_decode($proc->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            };
            $failed = $run('start', 1);
            self::assertSame('encode:high', $failed['stage']);
            self::assertDirectoryDoesNotExist($root.'/published');
            $state = $run('status', 0);
            self::assertSame(['vlow'], array_keys($state['tracks']));
            $file = glob($root.'/private/*/*/vlow/segment_00000.m4s')[0];
            $source = file_get_contents($root.'/input.mp4');
            file_put_contents($root.'/input.mp4', substr($source, 0, -1).(substr($source, -1) ^ "\x01"));
            $run('resume', 1);
            self::assertSame(1, $run('status', 0)['attempt']);
            file_put_contents($root.'/input.mp4', $source);
            rename($file, $file.'.backup');
            symlink($file.'.backup', $file);
            $run('resume', 1);
            unlink($file);
            rename($file.'.backup', $file);
            $original = file_get_contents($file);
            file_put_contents($file, $original ^ str_repeat("\x01", strlen($original)));
            $run('resume', 1);
            self::assertDirectoryDoesNotExist($root.'/published');
            file_put_contents($file, $original);
            $result = $run('resume', 0);
            self::assertNotSame($failed['pid'], $result['pid']);
            self::assertSame(['low'], $result['reused']);
            self::assertSame('completed', $result['status']);
            self::assertSame('success', $result['report']['status']);
            self::assertSame(hash('sha256', $original), hash_file('sha256', $root.'/published/vlow/segment_00000.m4s'));
            self::assertSame(2, substr_count(file_get_contents($root.'/published/master.m3u8'), '#EXT-X-STREAM-INF:'));
            $run('resume', 1);
            $trace = file($root.'/trace', FILE_IGNORE_NEW_LINES);
            self::assertSame(['low', 'high', 'interrupted', 'high'], array_map(static fn ($line) => explode(' ', $line)[0], $trace));
            self::assertStringEndsWith(' True', $trace[2]);
        } finally {
            $files = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
            foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }
}
