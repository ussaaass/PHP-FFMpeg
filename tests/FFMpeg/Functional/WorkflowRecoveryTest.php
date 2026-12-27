<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\{ExecutableFinder, Process};

final class WorkflowRecoveryTest extends TestCase
{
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
