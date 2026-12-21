<?php

declare(strict_types=1);

/**
 * Stream-slice a fragmented MP4 (produced with `+frag_keyframe` and
 * `-frag_duration 500000`) into HLS segments cut strictly on video keyframes
 * against a common absolute timeline (B27, B31, B32).
 *
 * Keeps only box offsets and timing metadata in memory — never loads the full
 * input file into RAM.
 *
 * Usage:
 *   php slice-fmp4-hls.php <frag.mp4> <output-dir> [target-segment-seconds=4]
 */

if ($argc < 3) {
    fwrite(STDERR, "Usage: php {$argv[0]} <frag.mp4> <output-dir> [target-segment-seconds=4]\n");
    exit(1);
}

$inputPath = $argv[1];
$outputDir = $argv[2];
$targetSec = isset($argv[3]) ? (float) $argv[3] : 4.0;
if (!is_file($inputPath)) {
    fwrite(STDERR, "Error: input fMP4 not found: {$inputPath}\n");
    exit(1);
}
if ($targetSec <= 0.0) {
    fwrite(STDERR, "Error: target segment duration must be positive.\n");
    exit(1);
}
if (!is_dir($outputDir) && !mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
    fwrite(STDERR, "Error: unable to create output directory: {$outputDir}\n");
    exit(1);
}

$fileSize = filesize($inputPath);
if ($fileSize === false || $fileSize <= 0) {
    fwrite(STDERR, "Error: invalid or empty input fMP4: {$inputPath}\n");
    exit(1);
}

$fp = fopen($inputPath, 'rb');
if ($fp === false) {
    fwrite(STDERR, "Error: unable to open input fMP4: {$inputPath}\n");
    exit(1);
}

function readExact($fp, int $offset, int $length): string
{
    if ($length === 0) {
        return '';
    }
    if (fseek($fp, $offset, SEEK_SET) !== 0) {
        throw new RuntimeException("Unable to seek to offset {$offset}.");
    }
    $buf = '';
    while (strlen($buf) < $length) {
        $chunk = fread($fp, $length - strlen($buf));
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException("Unexpected EOF reading {$length} bytes at offset {$offset}.");
        }
        $buf .= $chunk;
    }
    return $buf;
}

function streamRangeToFile($src, int $start, int $length, $dst): void
{
    if (fseek($src, $start, SEEK_SET) !== 0) {
        throw new RuntimeException("Unable to seek source to offset {$start}.");
    }
    $remaining = $length;
    while ($remaining > 0) {
        $chunk = fread($src, min(65536, $remaining));
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException("Unexpected EOF while copying range at offset {$start}.");
        }
        $written = 0;
        $chunkLen = strlen($chunk);
        while ($written < $chunkLen) {
            $n = fwrite($dst, substr($chunk, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Failed writing sliced output file.');
            }
            $written += $n;
        }
        $remaining -= $chunkLen;
    }
}

function u32(string $s, int $off): int
{
    $v = unpack('Nval', substr($s, $off, 4));
    if ($v === false) {
        throw new RuntimeException('Truncated uint32.');
    }
    return (int) $v['val'];
}

function u64(string $s, int $off): int
{
    return (u32($s, $off) << 32) | u32($s, $off + 4);
}

/** @return array<int,array{type:string,start:int,payload:int,end:int}> */
function parseBoxesMem(string $s, int $start, int $end): array
{
    $out = [];
    $off = $start;
    while ($off < $end) {
        if ($off + 8 > $end) {
            throw new RuntimeException("Truncated MP4 box header at offset {$off}.");
        }
        $size = u32($s, $off);
        $type = substr($s, $off + 4, 4);
        $hdr = 8;
        if ($size === 1) {
            if ($off + 16 > $end) {
                throw new RuntimeException("Truncated 64-bit box header for {$type}.");
            }
            $size = u64($s, $off + 8);
            $hdr = 16;
        } elseif ($size === 0) {
            $size = $end - $off;
        }
        if ($size < $hdr || $off + $size > $end) {
            throw new RuntimeException("Invalid or truncated box {$type} at offset {$off}.");
        }
        $out[] = ['type' => $type, 'start' => $off, 'payload' => $off + $hdr, 'end' => $off + $size];
        $off += $size;
    }
    return $out;
}

function findFirst(array $boxes, string $type): ?array
{
    foreach ($boxes as $b) {
        if ($b['type'] === $type) {
            return $b;
        }
    }
    return null;
}

// 1. Scan top-level box headers only (B32: zero full-file buffering).
$top = [];
$off = 0;
while ($off < $fileSize) {
    if ($off + 8 > $fileSize) {
        throw new RuntimeException("Truncated top-level MP4 box header at offset {$off}.");
    }
    $hdrBytes = readExact($fp, $off, 8);
    $size = u32($hdrBytes, 0);
    $type = substr($hdrBytes, 4, 4);
    $hdr = 8;
    if ($size === 1) {
        if ($off + 16 > $fileSize) {
            throw new RuntimeException("Truncated 64-bit top-level box header for {$type}.");
        }
        $size = u64(readExact($fp, $off + 8, 8), 0);
        $hdr = 16;
    } elseif ($size === 0) {
        $size = $fileSize - $off;
    }
    if ($size < $hdr || $off + $size > $fileSize) {
        throw new RuntimeException("Invalid or truncated top-level box {$type} at offset {$off}.");
    }
    $top[] = ['type' => $type, 'start' => $off, 'payload' => $off + $hdr, 'end' => $off + $size];
    $off += $size;
}

$ftyp = findFirst($top, 'ftyp');
$moov = findFirst($top, 'moov');
if ($ftyp === null || $moov === null) {
    fwrite(STDERR, "Error: input fMP4 must contain ftyp and moov boxes.\n");
    exit(1);
}

// 2. Parse moov (small metadata box) for video track ID, timescale, and trex defaults.
$moovBytes = readExact($fp, $moov['start'], $moov['end'] - $moov['start']);
$moovChildren = parseBoxesMem($moovBytes, 8 + ($moov['payload'] - $moov['start'] - 8), strlen($moovBytes));
$videoTrackId = null;
$videoTimescale = null;
$defaultSampleDurations = [];
$defaultSampleFlags = [];

$mvex = findFirst($moovChildren, 'mvex');
if ($mvex !== null) {
    foreach (parseBoxesMem($moovBytes, $mvex['payload'], $mvex['end']) as $mb) {
        if ($mb['type'] === 'trex' && $mb['end'] - $mb['payload'] >= 24) {
            $tid = u32($moovBytes, $mb['payload'] + 4);
            $defaultSampleDurations[$tid] = u32($moovBytes, $mb['payload'] + 12);
            $defaultSampleFlags[$tid] = u32($moovBytes, $mb['payload'] + 20);
        }
    }
}

foreach ($moovChildren as $child) {
    if ($child['type'] !== 'trak') {
        continue;
    }
    $tc = parseBoxesMem($moovBytes, $child['payload'], $child['end']);
    $tkhd = findFirst($tc, 'tkhd');
    $mdia = findFirst($tc, 'mdia');
    if ($tkhd === null || $mdia === null) {
        continue;
    }
    $tkhdVer = ord($moovBytes[$tkhd['payload']]);
    $trackId = $tkhdVer === 1 ? u32($moovBytes, $tkhd['payload'] + 20) : u32($moovBytes, $tkhd['payload'] + 12);
    $mc = parseBoxesMem($moovBytes, $mdia['payload'], $mdia['end']);
    $hdlr = findFirst($mc, 'hdlr');
    $mdhd = findFirst($mc, 'mdhd');
    if ($hdlr === null || $mdhd === null) {
        continue;
    }
    if (substr($moovBytes, $hdlr['payload'] + 8, 4) === 'vide') {
        $mdhdVer = ord($moovBytes[$mdhd['payload']]);
        $videoTrackId = $trackId;
        $videoTimescale = $mdhdVer === 1 ? u32($moovBytes, $mdhd['payload'] + 20) : u32($moovBytes, $mdhd['payload'] + 12);
        break;
    }
}

if ($videoTrackId === null || $videoTimescale === null || $videoTimescale <= 0) {
    fwrite(STDERR, "Error: unable to determine video track ID and timescale from moov.\n");
    exit(1);
}

// 3. Stream clean init.mp4 (ftyp + moov only).
$initFp = fopen($outputDir . '/init.mp4', 'wb');
if ($initFp === false) {
    fwrite(STDERR, "Error: unable to write init.mp4.\n");
    exit(1);
}
streamRangeToFile($fp, $ftyp['start'], $ftyp['end'] - $ftyp['start'], $initFp);
streamRangeToFile($fp, $moov['start'], $moov['end'] - $moov['start'], $initFp);
fclose($initFp);
$initSize = ($ftyp['end'] - $ftyp['start']) + ($moov['end'] - $moov['start']);

// 4. Parse moof metadata only (offsets + video timing + sync sample keyframe flag).
$units = [];
$pendingMoof = null;
foreach ($top as $box) {
    if ($box['type'] === 'moof') {
        if ($pendingMoof !== null) {
            throw new RuntimeException('Consecutive moof without mdat.');
        }
        $pendingMoof = $box;
    } elseif ($box['type'] === 'mdat') {
        if ($pendingMoof === null) {
            throw new RuntimeException('Orphan mdat without moof.');
        }
        $moofBytes = readExact($fp, $pendingMoof['start'], $pendingMoof['end'] - $pendingMoof['start']);
        $moofHeader = $pendingMoof['payload'] - $pendingMoof['start'];
        $hasVideo = false;
        $videoStart = null;
        $videoDur = 0;
        $firstSampleFlags = null;

        foreach (parseBoxesMem($moofBytes, $moofHeader, strlen($moofBytes)) as $mc) {
            if ($mc['type'] !== 'traf') {
                continue;
            }
            $trc = parseBoxesMem($moofBytes, $mc['payload'], $mc['end']);
            $tfhd = findFirst($trc, 'tfhd');
            if ($tfhd === null) {
                continue;
            }
            $tfhdFlags = u32($moofBytes, $tfhd['payload']) & 0xffffff;
            $tid = u32($moofBytes, $tfhd['payload'] + 4);
            if ($tid !== $videoTrackId) {
                continue;
            }
            $hasVideo = true;
            $pos = $tfhd['payload'] + 8;
            if ($tfhdFlags & 0x000001) { $pos += 8; } // base_data_offset
            if ($tfhdFlags & 0x000002) { $pos += 4; } // sample_description_index
            $defDur = $defaultSampleDurations[$tid] ?? 0;
            if ($tfhdFlags & 0x000008) { $defDur = u32($moofBytes, $pos); $pos += 4; }
            if ($tfhdFlags & 0x000010) { $pos += 4; } // default_sample_size
            $defFlags = $defaultSampleFlags[$tid] ?? 0;
            if ($tfhdFlags & 0x000020) { $defFlags = u32($moofBytes, $pos); $pos += 4; }

            $tfdt = findFirst($trc, 'tfdt');
            if ($tfdt !== null) {
                $tfdtVer = ord($moofBytes[$tfdt['payload']]);
                $videoStart = $tfdtVer === 1 ? u64($moofBytes, $tfdt['payload'] + 4) : u32($moofBytes, $tfdt['payload'] + 4);
            }

            foreach ($trc as $tb) {
                if ($tb['type'] !== 'trun') {
                    continue;
                }
                $trFlags = u32($moofBytes, $tb['payload']) & 0xffffff;
                $sampleCount = u32($moofBytes, $tb['payload'] + 4);
                $tp = $tb['payload'] + 8;
                if ($trFlags & 0x000001) { $tp += 4; } // data_offset
                $trunFirstFlags = null;
                if ($trFlags & 0x000004) {
                    $trunFirstFlags = u32($moofBytes, $tp);
                    $tp += 4;
                }
                $hasDur = ($trFlags & 0x000100) !== 0;
                $hasSize = ($trFlags & 0x000200) !== 0;
                $hasFlags = ($trFlags & 0x000400) !== 0;
                $hasCto = ($trFlags & 0x000800) !== 0;
                for ($s = 0; $s < $sampleCount; ++$s) {
                    if ($hasDur) { $videoDur += u32($moofBytes, $tp); $tp += 4; }
                    else { $videoDur += $defDur; }
                    if ($hasSize) { $tp += 4; }
                    $sampleFlags = $defFlags;
                    if ($hasFlags) {
                        $sampleFlags = u32($moofBytes, $tp);
                        $tp += 4;
                    } elseif ($s === 0 && $trunFirstFlags !== null) {
                        $sampleFlags = $trunFirstFlags;
                    }
                    if ($firstSampleFlags === null) {
                        $firstSampleFlags = $sampleFlags;
                    }
                    if ($hasCto) { $tp += 4; }
                }
            }
        }

        // ISO/IEC 14496-12: sample_is_non_sync_sample is bit 0x10000 (0 means sync/keyframe).
        $isSync = $hasVideo && $firstSampleFlags !== null && (($firstSampleFlags & 0x00010000) === 0);
        $units[] = [
            'start' => $pendingMoof['start'],
            'size' => $box['end'] - $pendingMoof['start'],
            'hasVideo' => $hasVideo,
            'isSync' => $isSync,
            'videoStart' => $videoStart,
            'videoDur' => $videoDur,
            'firstFlags' => $firstSampleFlags,
        ];
        $pendingMoof = null;
    }
}

if ($pendingMoof !== null || $units === []) {
    fwrite(STDERR, "Error: incomplete or empty fragmented MP4.\n");
    exit(1);
}

// 5. Cut ONLY on video sync samples (keyframes) aligned to the absolute timeline (B31).
$segments = [];
$cur = [];
$originStart = null;
$curStart = null;
$curEnd = null;
$nextTargetIndex = 1;
$toleranceTicks = 0.05 * $videoTimescale;

foreach ($units as $unit) {
    if ($originStart === null && $unit['hasVideo'] && $unit['videoStart'] !== null) {
        $originStart = $unit['videoStart'];
    }
    if ($cur !== [] && $unit['hasVideo'] && $unit['isSync'] && $unit['videoStart'] !== null && $originStart !== null) {
        $nextBoundary = $originStart + ($nextTargetIndex * $targetSec * $videoTimescale);
        if ($unit['videoStart'] >= ($nextBoundary - $toleranceTicks)) {
            $segments[] = ['units' => $cur, 'start' => $curStart, 'duration' => max(0.0, ($curEnd - $curStart) / $videoTimescale)];
            $cur = [];
            $curStart = null;
            $curEnd = null;
            $nextTargetIndex += 1;
            // Catch up if a GOP exceeded one target interval.
            while ($unit['videoStart'] >= ($originStart + ($nextTargetIndex * $targetSec * $videoTimescale) - $toleranceTicks)) {
                $nextTargetIndex += 1;
            }
        }
    }
    $cur[] = $unit;
    if ($unit['hasVideo'] && $unit['videoStart'] !== null) {
        if ($curStart === null) {
            $curStart = $unit['videoStart'];
        }
        $curEnd = $unit['videoStart'] + $unit['videoDur'];
    }
}
if ($cur !== []) {
    $segments[] = [
        'units' => $cur,
        'start' => $curStart,
        'duration' => ($curStart !== null && $curEnd !== null) ? max(0.0, ($curEnd - $curStart) / $videoTimescale) : 0.0,
    ];
}

// 6. Stream each segment to disk and verify keyframe start + 4s / 500ms tolerances.
$maxDur = 0.0;
$playlistLines = [
    '#EXTM3U',
    '#EXT-X-VERSION:7',
    '#EXT-X-TARGETDURATION:4',
    '#EXT-X-MEDIA-SEQUENCE:0',
    '#EXT-X-PLAYLIST-TYPE:VOD',
    '#EXT-X-MAP:URI="init.mp4"',
];
$report = [];
$failed = false;
$allIndependent = true;
$errors = [];

foreach ($segments as $idx => $seg) {
    $name = sprintf('seg-%05d.m4s', $idx);
    $segFp = fopen($outputDir . '/' . $name, 'wb');
    if ($segFp === false) {
        throw new RuntimeException("Unable to open output segment {$name}.");
    }
    $segBytesLen = 0;
    $videoMoofs = 0;
    $maxUnitBytes = 0;
    $maxVideoUnitMs = 0.0;
    $firstVideoUnit = null;
    foreach ($seg['units'] as $u) {
        streamRangeToFile($fp, $u['start'], $u['size'], $segFp);
        $segBytesLen += $u['size'];
        if ($u['size'] > $maxUnitBytes) {
            $maxUnitBytes = $u['size'];
        }
        if ($u['hasVideo']) {
            if ($firstVideoUnit === null) {
                $firstVideoUnit = $u;
            }
            ++$videoMoofs;
            $durMs = ($u['videoDur'] / $videoTimescale) * 1000.0;
            if ($durMs > $maxVideoUnitMs) {
                $maxVideoUnitMs = $durMs;
            }
        }
    }
    fclose($segFp);

    $startsWithKeyframe = $firstVideoUnit !== null && $firstVideoUnit['isSync'];
    if (!$startsWithKeyframe) {
        $allIndependent = false;
        $failed = true;
        $errors[] = sprintf(
            'Segment %s does not start on a video keyframe (firstStart=%s, flags=%s).',
            $name,
            $firstVideoUnit !== null && $firstVideoUnit['videoStart'] !== null ? sprintf('%.3fs', $firstVideoUnit['videoStart'] / $videoTimescale) : 'none',
            $firstVideoUnit !== null && $firstVideoUnit['firstFlags'] !== null ? sprintf('0x%08x', $firstVideoUnit['firstFlags']) : 'none'
        );
    }

    $dur = round($seg['duration'], 6);
    if ($dur > $maxDur) {
        $maxDur = $dur;
    }
    $playlistLines[] = sprintf('#EXTINF:%.6f,', $dur);
    $playlistLines[] = $name;

    $isFinal = ($idx === count($segments) - 1);
    $report[$name] = [
        'bytes' => $segBytesLen,
        'extinf' => $dur,
        'startsWithKeyframe' => $startsWithKeyframe,
        'firstVideoDts' => $firstVideoUnit !== null && $firstVideoUnit['videoStart'] !== null ? round($firstVideoUnit['videoStart'] / $videoTimescale, 6) : null,
        'firstVideoFlags' => $firstVideoUnit !== null && $firstVideoUnit['firstFlags'] !== null ? sprintf('0x%08x', $firstVideoUnit['firstFlags']) : null,
        'moofCount' => count($seg['units']),
        'videoMoofCount' => $videoMoofs,
        'maxMoofMdatBytes' => $maxUnitBytes,
        'maxVideoUnitDurationMs' => round($maxVideoUnitMs, 2),
        'isFinal' => $isFinal,
    ];
    // B33: only exempt the lower bound for the final tail segment; oversized segments
    // (including a sole unsplit segment or a long tail) must fail with missing sync boundary.
    if ($dur > $targetSec + 0.25) {
        $failed = true;
        $errors[] = sprintf('Segment %s duration %.3fs exceeds target %.3fs + 0.25s tolerance (missing sync/keyframe boundary).', $name, $dur, $targetSec);
    } elseif (!$isFinal && $dur < $targetSec - 0.25) {
        $failed = true;
        $errors[] = sprintf('Full segment %s duration %.3fs falls below target %.3fs - 0.25s tolerance.', $name, $dur, $targetSec);
    }
    // 20% tolerance above 500 ms target = 600 ms.
    if ($maxVideoUnitMs > 600.0) {
        $failed = true;
        $errors[] = sprintf('Segment %s maxVideoUnitDurationMs %.2f exceeds 600.00ms tolerance.', $name, $maxVideoUnitMs);
    }
}

fclose($fp);

$playlistLines[2] = '#EXT-X-TARGETDURATION:' . max(1, (int) ceil($maxDur));
$playlistLines[] = '#EXT-X-ENDLIST';
$playlistBytes = implode("\n", $playlistLines) . "\n";
$reportBytes = json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
if (file_put_contents($outputDir . '/index.m3u8', $playlistBytes) !== strlen($playlistBytes)) {
    throw new RuntimeException('Failed writing index.m3u8.');
}
if (file_put_contents($outputDir . '/fragment-report.json', $reportBytes) !== strlen($reportBytes)) {
    throw new RuntimeException('Failed writing fragment-report.json.');
}

echo json_encode([
    'segments' => count($segments),
    'peakMemoryBytes' => memory_get_peak_usage(true),
    'initBytes' => $initSize,
    'videoTrackId' => $videoTrackId,
    'videoTimescale' => $videoTimescale,
    'targetDuration' => max(1, (int) ceil($maxDur)),
    'allIndependent' => $allIndependent,
    'errors' => $errors,
    'failed' => $failed,
], JSON_THROW_ON_ERROR) . "\n";

exit($failed ? 2 : 0);
