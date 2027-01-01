<?php
declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Ladder\ComplexityAnalyzer;
use PHPUnit\Framework\TestCase;

final class ComplexityAnalyzerTest extends TestCase
{
    public function testBoundedLocalInputAndChildCleanup(): void
    {
        if (!function_exists('posix_kill')) self::markTestSkipped('POSIX process checks required');
        $tool = realpath(tempnam(sys_get_temp_dir(),'scan-'));
        $file = $tool.'.mp4';
        $pidFile = $tool.'.pid';
        try {
            file_put_contents($tool,"#!/bin/sh\necho \$\$ > \"\$0.pid\"\nexec sleep 15\n");
            chmod($tool,0700);
            $analyzer = new ComplexityAnalyzer(ffprobe:$tool,ffmpeg:$tool);
            self::assertSame('local',$analyzer->analyze('https://example.invalid/title.mp4')['reason']);
            file_put_contents($file,'invalid');
            self::assertSame('container',$analyzer->analyze($file)['reason']);
            $fp = fopen($file,'wb');
            try { self::assertTrue(ftruncate($fp,67108865)); } finally { fclose($fp); }
            self::assertSame('budget',$analyzer->analyze($file)['reason']);
            file_put_contents($file,'testftyp');
            foreach (['timeout','cancelled'] as $reason) {
                $service = new ComplexityAnalyzer(timeout:$reason === 'timeout' ? 2 : 5,ffprobe:$tool,ffmpeg:$tool);
                $ready = static fn()=>is_file($pidFile) && str_ends_with((string)file_get_contents($pidFile),"\n");
                $r = $service->analyze($file, $reason === 'cancelled' ? $ready : null);
                self::assertSame($reason,$r['reason']);
                self::assertFalse($r['complete']);
                self::assertSame(1,$r['cost']['processes']);
                $pid = (int)file_get_contents($pidFile);
                self::assertGreaterThan(1,$pid);
                self::assertFalse(posix_kill($pid,0));
                unlink($pidFile);
            }
            file_put_contents($tool,"#!/bin/sh\nexec head -c 2097153 /dev/zero\n");
            self::assertSame('pressure',$analyzer->analyze($file)['reason']);
            $changed = $analyzer->analyze($file,static function () use ($file) {
                file_put_contents($file,'editftyp');
                return false;
            });
            self::assertSame('identity',$changed['reason']);
            self::assertFalse($changed['complete']);
            self::assertNull($changed['sampling']);
        } finally {
            foreach ([$file,$tool,$pidFile] as $path) if (is_file($path)) unlink($path);
        }
    }
}
