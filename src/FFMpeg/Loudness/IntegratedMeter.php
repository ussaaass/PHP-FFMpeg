<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

/** @internal One independent ebur128 decode; never use the rounded summary for acceptance. */
final class IntegratedMeter
{
    // Histogram bins are 0.01 LU wide, metadata is printed to three decimals.
    public const GUARD = 0.011;

    public static function read(Run $run, array $base, int $index, int $samples, int $rate, bool $dual, string $prefix = ''): array
    {
        $start = hrtime(true);
        $path = end($base);
        $tag = 'r'.bin2hex(random_bytes(12));
        $graph = $prefix."ebur128@$tag=metadata=1:dualmono=".(int)$dual.",ametadata=add:key=f12:value=$tag,ametadata=print:file=-";
        $frames = 0;
        $tail = '';
        $last = null;
        $step = intdiv($rate, 10);
        if ($rate % 10) $run->fail('reference_rate');
        $blocks = intdiv($samples, $step);
        $log = $run->execute([...$base,'-map',"0:$index",'-af',$graph,'-f','null','-'], true,
            static function (string $chunk) use ($run,$tag,$blocks,&$tail,&$frames,&$last) {
                $records = explode("f12=$tag\n", $tail.$chunk);
                $tail = array_pop($records);
                if (strlen($tail)>4096) $run->fail('reference_data');
                foreach ($records as $record) {
                    if (!preg_match('/\Aframe:(\d+)\h+pts:\S+\h+pts_time:\S+\h*\n/', $record, $header)
                        || (int)$header[1] !== $frames) $run->fail('reference_frame');
                    $count = preg_match_all('/^lavfi\.r128\.I=(-?\d{1,3}\.\d{3})$/m', $record, $value);
                    if ($frames++ >= $blocks) {
                        if ($count) $run->fail('reference_length');
                        continue;
                    }
                    if ($count !== 1 || substr_count($record,'lavfi.r128.I=') !== 1) $run->fail('reference_data');
                    $last = (float)$value[1][0];
                    if ($last < -70 || $last > 30) $run->fail('reference_data');
                }
            });
        if (!preg_match('/^Input #0, [^\r\n]+, from \x27'.preg_quote($path,'/').'\x27:/m', $log)
            || !preg_match('/^\h*Stream #0:'.$index.' -> #0:0 /m', $log)) $run->fail('reference_input');
        if ($tail !== '' || $frames !== $blocks + (int)($samples % $step !== 0) || $last === null
            || preg_match_all('/^\[ebur128@'.$tag.' @ [a-fA-F0-9x]+\] Summary:\s+Integrated loudness:\s+I:\s+(-?\d+\.\d) LUFS/m', $log, $summary) !== 1
            || abs((float)$summary[1][0]-$last) > .051) $run->fail('reference_length');
        if ($blocks < 4 || $last <= -70) $run->fail('reference_unmeasurable');
        return ['method'=>'ebur128.metadata.I','integrated'=>$last,'guard'=>self::GUARD,'frames'=>$frames,
            'blocks'=>$blocks-3,'dualMono'=>$dual,'seconds'=>(hrtime(true)-$start)/1e9];
    }
}
