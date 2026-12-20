<?php

declare(strict_types=1);

/**
 * Slice a fragmented MP4 (produced with `-frag_duration 500000`) into 4-second
 * fMP4 HLS segments while preserving internal ~500 ms `moof`/`mdat` pairs (B27).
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

$bytes = file_get_contents($inputPath);
if ($bytes === false || $bytes === '') {
    fwrite(STDERR, "Error: unable to read input fMP4: {$inputPath}\n");
    exit(1);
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
    $hi = u32($s, $off);
    $lo = u32($s, $off + 4);
    return ($hi << 32) | $lo;
}

/** @return array<int,array{type:string,start:int,payload:int,end:int}> */
function parseBoxes(string $s, int $start, int $end): array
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

$top = parseBoxes($bytes, 0, strlen($bytes));
$ftyp = findFirst($top, 'ftyp');
$moov = findFirst($top, 'moov');
if ($ftyp === null || $moov === null) {
    fwrite(STDERR, "Error: input fMP4 must contain ftyp and moov boxes.\n");
    exit(1);
}

// Extract video track ID, timescale, and trex default sample duration.
$moovChildren = parseBoxes($bytes, $moov['payload'], $moov['end']);
$videoTrackId = null;
$videoTimescale = null;
$defaultSampleDurations = [];

$mvex = findFirst($moovChildren, 'mvex');
if ($mvex !== null) {
    foreach (parseBoxes($bytes, $mvex['payload'], $mvex['end']) as $mb) {
        if ($mb['type'] === 'trex' && $mb['end'] - $mb['payload'] >= 24) {
            $tid = u32($bytes, $mb['payload'] + 4);
            $defaultSampleDurations[$tid] = u32($bytes, $mb['payload'] + 12);
        }
    }
}

foreach ($moovChildren as $child) {
    if ($child['type'] !== 'trak') {
        continue;
    }
    $tc = parseBoxes($bytes, $child['payload'], $child['end']);
    $tkhd = findFirst($tc, 'tkhd');
    $mdia = findFirst($tc, 'mdia');
    if ($tkhd === null || $mdia === null) {
        continue;
    }
    $tkhdVer = ord($bytes[$tkhd['payload']]);
    $trackId = $tkhdVer === 1 ? u32($bytes, $tkhd['payload'] + 20) : u32($bytes, $tkhd['payload'] + 12);
    $mc = parseBoxes($bytes, $mdia['payload'], $mdia['end']);
    $hdlr = findFirst($mc, 'hdlr');
    $mdhd = findFirst($mc, 'mdhd');
    if ($hdlr === null || $mdhd === null) {
        continue;
    }
    $handler = substr($bytes, $hdlr['payload'] + 8, 4);
    if ($handler === 'vide') {
        $mdhdVer = ord($bytes[$mdhd['payload']]);
        $videoTrackId = $trackId;
        $videoTimescale = $mdhdVer === 1 ? u32($bytes, $mdhd['payload'] + 20) : u32($bytes, $mdhd['payload'] + 12);
        break;
    }
}

if ($videoTrackId === null || $videoTimescale === null || $videoTimescale <= 0) {
    fwrite(STDERR, "Error: unable to determine video track ID and timescale from moov.\n");
    exit(1);
}

// Write clean init.mp4 (ftyp + moov only).
$initBytes = substr($bytes, $ftyp['start'], $ftyp['end'] - $ftyp['start'])
    . substr($bytes, $moov['start'], $moov['end'] - $moov['start']);
file_put_contents($outputDir . '/init.mp4', $initBytes);

// Collect every moof+mdat pair with video track timing metadata.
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
        $raw = substr($bytes, $pendingMoof['start'], $box['end'] - $pendingMoof['start']);
        $hasVideo = false;
        $videoStart = null;
        $videoDur = 0;

        foreach (parseBoxes($bytes, $pendingMoof['payload'], $pendingMoof['end']) as $mc) {
            if ($mc['type'] !== 'traf') {
                continue;
            }
            $trc = parseBoxes($bytes, $mc['payload'], $mc['end']);
            $tfhd = findFirst($trc, 'tfhd');
            if ($tfhd === null) {
                continue;
            }
            $tfhdFlags = u32($bytes, $tfhd['payload']) & 0xffffff;
            $tid = u32($bytes, $tfhd['payload'] + 4);
            if ($tid !== $videoTrackId) {
                continue;
            }
            $hasVideo = true;
            $pos = $tfhd['payload'] + 8;
            if ($tfhdFlags & 0x000001) { $pos += 8; } // base_data_offset
            if ($tfhdFlags & 0x000002) { $pos += 4; } // sample_description_index
            $defDur = $defaultSampleDurations[$tid] ?? 0;
            if ($tfhdFlags & 0x000008) {
                $defDur = u32($bytes, $pos);
                $pos += 4;
            }

            $tfdt = findFirst($trc, 'tfdt');
            if ($tfdt !== null) {
                $tfdtVer = ord($bytes[$tfdt['payload']]);
                $videoStart = $tfdtVer === 1 ? u64($bytes, $tfdt['payload'] + 4) : u32($bytes, $tfdt['payload'] + 4);
            }

            foreach ($trc as $tb) {
                if ($tb['type'] !== 'trun') {
                    continue;
                }
                $trFlags = u32($bytes, $tb['payload']) & 0xffffff;
                $sampleCount = u32($bytes, $tb['payload'] + 4);
                $tp = $tb['payload'] + 8;
                if ($trFlags & 0x000001) { $tp += 4; } // data_offset
                if ($trFlags & 0x000004) { $tp += 4; } // first_sample_flags
                $hasDur = ($trFlags & 0x000100) !== 0;
                $hasSize = ($trFlags & 0x000200) !== 0;
                $hasFlags = ($trFlags & 0x000400) !== 0;
                $hasCto = ($trFlags & 0x000800) !== 0;
                for ($s = 0; $s < $sampleCount; ++$s) {
                    if ($hasDur) {
                        $videoDur += u32($bytes, $tp);
                        $tp += 4;
                    } else {
                        $videoDur += $defDur;
                    }
                    if ($hasSize) { $tp += 4; }
                    if ($hasFlags) { $tp += 4; }
                    if ($hasCto) { $tp += 4; }
                }
            }
        }

        $units[] = [
            'raw' => $raw,
            'size' => strlen($raw),
            'hasVideo' => $hasVideo,
            'videoStart' => $videoStart,
            'videoDur' => $videoDur,
        ];
        $pendingMoof = null;
    }
}

if ($pendingMoof !== null || $units === []) {
    fwrite(STDERR, "Error: incomplete or empty fragmented MP4.\n");
    exit(1);
}

// Group moof/mdat units into target-second HLS segments on exact media time.
$segments = [];
$cur = [];
$curStart = null;
$curEnd = null;
$targetTicks = $targetSec * $videoTimescale;
$toleranceTicks = 0.05 * $videoTimescale; // ~1-1.5 frame tolerance

foreach ($units as $unit) {
    if ($cur !== [] && $unit['hasVideo'] && $unit['videoStart'] !== null && $curStart !== null) {
        if (($unit['videoStart'] - $curStart) >= ($targetTicks - $toleranceTicks)) {
            $segments[] = ['units' => $cur, 'duration' => max(0.0, ($curEnd - $curStart) / $videoTimescale)];
            $cur = [];
            $curStart = null;
            $curEnd = null;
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
        'duration' => ($curStart !== null && $curEnd !== null) ? max(0.0, ($curEnd - $curStart) / $videoTimescale) : 0.0,
    ];
}

// Emit seg-%05d.m4s, index.m3u8, and strict per-segment verification report.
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

foreach ($segments as $idx => $seg) {
    $name = sprintf('seg-%05d.m4s', $idx);
    $segBytes = '';
    $videoMoofs = 0;
    $maxUnitBytes = 0;
    $maxVideoUnitMs = 0.0;
    foreach ($seg['units'] as $u) {
        $segBytes .= $u['raw'];
        if ($u['size'] > $maxUnitBytes) {
            $maxUnitBytes = $u['size'];
        }
        if ($u['hasVideo']) {
            ++$videoMoofs;
            $durMs = ($u['videoDur'] / $videoTimescale) * 1000.0;
            if ($durMs > $maxVideoUnitMs) {
                $maxVideoUnitMs = $durMs;
            }
        }
    }
    file_put_contents($outputDir . '/' . $name, $segBytes);
    $dur = round($seg['duration'], 6);
    if ($dur > $maxDur) {
        $maxDur = $dur;
    }
    $playlistLines[] = sprintf('#EXTINF:%.6f,', $dur);
    $playlistLines[] = $name;

    $isFinal = ($idx === count($segments) - 1);
    $report[$name] = [
        'bytes' => strlen($segBytes),
        'extinf' => $dur,
        'moofCount' => count($seg['units']),
        'videoMoofCount' => $videoMoofs,
        'maxMoofMdatBytes' => $maxUnitBytes,
        'maxVideoUnitDurationMs' => round($maxVideoUnitMs, 2),
        'isFinal' => $isFinal,
    ];
    // Fail loudly if a full segment misses the 4s HLS or ~500 ms video fragment budget (with 20% tolerance).
    if (!$isFinal && abs($dur - $targetSec) > 0.25) {
        $failed = true;
    }
    if ($maxVideoUnitMs > 750.0) {
        $failed = true;
    }
}

$playlistLines[2] = '#EXT-X-TARGETDURATION:' . max(1, (int) ceil($maxDur));
$playlistLines[] = '#EXT-X-ENDLIST';
file_put_contents($outputDir . '/index.m3u8', implode("\n", $playlistLines) . "\n");
file_put_contents($outputDir . '/fragment-report.json', json_encode($report, JSON_PRETTY_PRINT) . "\n");

echo json_encode([
    'segments' => count($segments),
    'initBytes' => strlen($initBytes),
    'videoTrackId' => $videoTrackId,
    'videoTimescale' => $videoTimescale,
    'targetDuration' => max(1, (int) ceil($maxDur)),
    'failed' => $failed,
], JSON_THROW_ON_ERROR) . "\n";

exit($failed ? 2 : 0);
