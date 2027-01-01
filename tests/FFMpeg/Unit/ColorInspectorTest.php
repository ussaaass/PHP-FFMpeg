<?php
declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use FFMpeg\Color\CompactRows;
use FFMpeg\Inspection\ColorInspector;
use PHPUnit\Framework\TestCase;

final class ColorInspectorTest extends TestCase
{
    private function parse(string $data): array
    {
        $result = [];
        $rows = new CompactRows('frame=pts,duration:frame_side_data=side_data_type',
            static function (array $row) use (&$result) { $result[] = $row; });
        foreach (str_split($data, 7) as $chunk) $rows->push($chunk);
        $rows->finish();
        return $result;
    }

    public function testProjectedRecords(): void
    {
        $base = 'pts=0|duration=512';
        $side = 'side_data_type=Mastering display metadata';
        $a = $this->parse("$base|$side\n\n");
        self::assertSame($a, $this->parse("$base|side_datum/mastering_display_metadata:$side\n"));
        self::assertSame(['Mastering display metadata'], $a[0]['side']);
        foreach (["$base|\n", "|$base\n", "pts=0||duration=512\n", "$base|pts=0\n", "$base|bogus\n",
            "$base|other:pts=1\n", "pts=|duration=512\n", "pts=0\n", "$base\n\n", $base, str_repeat('x',8193)] as $line) {
            try { $this->parse($line); self::fail('Expected rejection'); }
            catch (\RuntimeException $e) {
                self::assertContains($e->getMessage(), ['record','duplicate','record.missing','pressure','truncated']);
            }
        }
    }

    public function testLocalOnlyAndLimits(): void
    {
        $inspector = new ColorInspector();
        self::assertSame('local', $inspector->inspect('https://invalid.example/file.mp4')['reason']);
        self::assertSame('tool.ffprobe', (new ColorInspector('/no/such/ffprobe'))->inspect(__FILE__)['reason']);
        self::assertSame('cancelled', $inspector->inspect(__FILE__, 'quick', static fn()=>true)['reason']);
        $path = tempnam(sys_get_temp_dir(), 'color-limit-');
        $fp = fopen($path,'wb');
        try {
            self::assertTrue(ftruncate($fp,268435457));
            $report = $inspector->inspect(realpath($path));
            self::assertSame('budget',$report['reason']);
            self::assertSame(0,$report['cost']['processes']);
        } finally { fclose($fp); unlink($path); }
    }

    public function testOutputBudgetAndInputIdentity(): void
    {
        $tool = realpath(tempnam(sys_get_temp_dir(), 'color-output-'));
        $input = realpath(tempnam(sys_get_temp_dir(), 'color-input-'));
        try {
            file_put_contents($tool, "#!/bin/sh\nexec head -c 1048577 /dev/zero\n");
            chmod($tool,0700);
            $service = new ColorInspector($tool);
            self::assertSame('pressure', $service->inspect($input)['reason']);
            $changed = $service->inspect($input, 'full', static function () use ($input) {
                file_put_contents($input,'changed');
                return false;
            });
            self::assertSame('identity',$changed['reason']);
            self::assertSame(0,$changed['cost']['processes']);
        } finally { unlink($input); unlink($tool); }
    }

    public function testStopsRunningChild(): void
    {
        if (!function_exists('posix_kill')) self::markTestSkipped('POSIX process check required');
        $tool = realpath(tempnam(sys_get_temp_dir(), 'color-probe-'));
        $pidFile = $tool.'.pid';
        try {
            file_put_contents($tool, "#!/bin/sh\necho \$\$ > \"\$0.pid\"\nexec sleep 10\n");
            chmod($tool,0700);
            foreach (['cancelled','timeout'] as $reason) {
                $inspector = new ColorInspector($tool, timeout: $reason === 'timeout' ? 0.5 : 3);
                $callback = $reason === 'cancelled' ? static fn()=>is_file($pidFile) : null;
                $report = $inspector->inspect(__FILE__, 'full', $callback);
                self::assertSame($reason,$report['reason']);
                self::assertSame(1,$report['cost']['processes']);
                $pid = (int)file_get_contents($pidFile);
                self::assertGreaterThan(1,$pid);
                self::assertFalse(posix_kill($pid,0));
                unlink($pidFile);
            }
        } finally { if (is_file($pidFile)) unlink($pidFile); unlink($tool); }
    }
}
