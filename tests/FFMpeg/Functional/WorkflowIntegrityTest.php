<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class WorkflowIntegrityTest extends TestCase
{
    /** @dataProvider truncatedRenditions */
    public function testSuccessfulTruncatedEncoderIsRejected(string $ladder, string $truncate, array $retained): void
    {
        $root = sys_get_temp_dir().'/f24-integrity-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root.'/private', 0700);
        try {
            (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
                '-t', '3', '-c:v', 'libx264', '-movflags', '+faststart', $root.'/input.mp4']))->mustRun();
            $scripts = dirname(__DIR__, 3).'/experiments/f24';
            $wrapper = $root.'/encoder';
            copy($scripts.'/integrity-encoder.sh', $wrapper);
            chmod($wrapper, 0700);
            $key = bin2hex(random_bytes(32));
            $process = static fn (string $action, string $fault) => new Process([PHP_BINARY, $scripts.'/recovery.php', $root, $action], null, [
                'F24_KEY' => $key, 'F24_ENCODER' => $wrapper, 'F24_LADDER' => $ladder,
                'F24_TRUNCATE' => $fault, 'F24_LIMIT' => '1', 'F24_EVENTS' => 'yes',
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
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                if ($file->isDir()) rmdir($file->getPathname());
                else unlink($file->getPathname());
            }
            rmdir($root);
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
        ];
    }
}
