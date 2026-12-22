<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use FFMpeg\Format\Hls\Workflow\HevcCodecStringResolver;

/** @internal Controlled FFmpeg output only. Container metadata cannot establish codec or payload validity. */
final class Fmp4Timeline
{
    private int $track;
    private int $scale;
    private string $codec;
    private string $sampleEntry;
    private EditWindow $edits;

    public function __construct(string $init)
    {
        self::require(strlen($init) <= 1048576 && PHP_INT_SIZE >= 8);
        $root = self::boxes($init);
        self::require(array_keys($root) === ['ftyp', 'moov']);
        $movie = self::boxes($root['moov']);
        $track = self::boxes(self::field($movie, 'trak'));
        $media = self::boxes(self::field($track, 'mdia'));
        $info = self::boxes(self::field($media, 'minf'));
        $table = self::boxes(self::field($info, 'stbl'));
        $extensions = self::boxes(self::field($movie, 'mvex'));
        $tkhd = self::field($track, 'tkhd');
        $mdhd = self::field($media, 'mdhd');
        $trex = self::field($extensions, 'trex');
        $stsd = self::field($table, 'stsd');
        self::require(strlen($tkhd) === 84 && ord($tkhd[0]) === 0 && strlen($mdhd) === 24 && self::word($mdhd, 0) === 0);
        $this->track = self::word($tkhd, 12);
        $this->scale = self::word($mdhd, 12);
        self::require($this->track > 0 && $this->scale > 0 && strlen($trex) === 24 && self::word($trex, 0) === 0
            && self::word($trex, 4) === $this->track && self::word($trex, 8) === 1);
        self::require(self::word($stsd, 0) === 0 && self::word($stsd, 4) === 1 && self::word($stsd, 8) === strlen($stsd) - 8);
        $this->codec = substr($stsd, 12, 4);
        $this->sampleEntry = substr($stsd, 16);
        self::require(in_array($this->codec, ['avc1', 'hvc1', 'mp4a'], true));
        $mvhd = self::field($movie, 'mvhd');
        $wide = self::word($mvhd, 0) === 0x1000000;
        self::require(($wide && strlen($mvhd) === 112) || (self::word($mvhd, 0) === 0 && strlen($mvhd) === 100));
        $movieScale = self::word($mvhd, $wide ? 20 : 12);
        self::require($movieScale > 0);
        $edits = isset($track['edts']) ? self::boxes($track['edts']) : [];
        self::require(!isset($track['edts']) || array_keys($edits) === ['elst']);
        $this->edits = new EditWindow($edits['elst'] ?? null, $movieScale, $this->scale);
    }

    public function videoCodec(): string
    {
        // VisualSampleEntry has 78 fixed bytes before its child boxes.
        $boxes = self::boxes(substr($this->sampleEntry, 78));
        if ($this->codec === 'hvc1') {
            return HevcCodecStringResolver::fromConfiguration(self::field($boxes, 'hvcC'), 'hvc1');
        }
        $config = self::field($boxes, 'avcC');
        self::require($this->codec === 'avc1' && strlen($config) >= 7 && ord($config[0]) === 1);
        return 'avc1.'.bin2hex(substr($config, 1, 3));
    }

    public function checkPlaybackOrigin(int $firstPts): void
    {
        $this->edits->checkPlaybackOrigin($this->codec === 'mp4a', $firstPts);
    }

    public function presentation(array $fragments, int $durationTicks, ?int $primingSamples = null): array
    {
        self::require(($this->codec === 'mp4a') === ($primingSamples !== null));
        return $this->edits->map($fragments, $durationTicks, $primingSamples);
    }

    /** Packets retain decode order and raw container timestamps. Pass the previous presentation end across fragments.
     * @return array{codec:string,timescale:int,startTicks:int,packetTicks:int,presentationStartTicks:int,presentationEndTicks:int,packets:array}
     */
    public function inspect(string $segment, int $expectedStart, ?int $expectedPresentationStart = null): array
    {
        self::require(strlen($segment) <= 67108864);
        $root = self::boxes($segment);
        self::require(in_array(array_keys($root), [['moof', 'mdat'], ['styp', 'sidx', 'moof', 'mdat']], true));
        $fragment = self::boxes($root['moof']);
        self::require(array_keys($fragment) === ['mfhd', 'traf']);
        self::require(strlen($fragment['mfhd']) === 8 && self::word($fragment['mfhd'], 0) === 0);
        $traf = self::boxes($fragment['traf']);
        self::require(array_keys($traf) === ['tfhd', 'tfdt', 'trun']);
        ['tfhd' => $header, 'tfdt' => $time, 'trun' => $run] = $traf;
        // default-base-is-moof, with explicit default duration, size and flags.
        self::require(strlen($header) === 20 && self::word($header, 0) === 0x20038 && self::word($header, 4) === $this->track);
        $defaultDuration = self::word($header, 8);
        $defaultSize = self::word($header, 12);
        $defaultFlags = self::word($header, 16);
        $version = self::word($time, 0);
        self::require(($version === 0 && strlen($time) === 8) || ($version === 0x1000000 && strlen($time) === 12));
        $cursor = $version ? unpack('J', $time, 4)[1] : self::word($time, 4);
        self::require($cursor >= 0 && $cursor === $expectedStart && $cursor <= ReleasePlan::MAX_SAFE);
        $fullBox = self::word($run, 0);
        $runVersion = $fullBox >> 24;
        $flags = $fullBox & 0xffffff;
        $composition = (bool) ($flags & 0x800);
        $count = self::word($run, 4);
        self::require($runVersion <= 1 && ($flags & ~0xf05) === 0 && ($flags & 1) && ($flags & 0x404) !== 0x404);
        self::require(!$composition || ($this->codec !== 'mp4a' && (!$expectedStart || $expectedPresentationStart !== null)));
        self::require($count > 0 && $count <= 65536 && self::word($run, 8) === strlen($root['moof']) + 16);
        $pos = ($flags & 4) ? 16 : 12;
        $stride = 4 * substr_count(decbin($flags >> 8), '1');
        self::require(strlen($run) === $pos + $stride * $count);
        $packets = [];
        $slots = [];
        $remaining = $root['mdat'];
        for ($i = 0; $i < $count; ++$i) {
            $duration = ($flags & 256) ? self::word($run, $pos) : $defaultDuration;
            if ($flags & 256) $pos += 4;
            $size = ($flags & 512) ? self::word($run, $pos) : $defaultSize;
            if ($flags & 512) $pos += 4;
            $sampleFlags = !$i && ($flags & 4) ? self::word($run, 12) : $defaultFlags;
            if ($flags & 1024) {
                $sampleFlags = self::word($run, $pos);
                $pos += 4;
            }
            $dependency = ($sampleFlags >> 24) & 3;
            self::require($dependency !== 3);
            $key = ($sampleFlags & 0x10000) === 0 && $dependency !== 1;
            self::require(($i || $key) && $size > 0 && $size <= $remaining && $duration > 0
                && $duration <= ReleasePlan::MAX_SAFE - $cursor);
            $pts = $cursor;
            if ($composition) {
                $offset = self::word($run, $pos);
                $pos += 4;
                if ($runVersion === 1 && $offset >= 0x80000000) $offset -= 0x100000000;
                $pts += $offset;
                // Closed CFR GOP: the sync sample presents first, then every frame slot occurs exactly once.
                $origin = $packets[0][1] ?? $pts;
                self::require($duration === ($packets[0][2] ?? $duration) && $origin >= 0 && $pts >= $origin
                    && $duration <= ReleasePlan::MAX_SAFE - $pts && ($pts - $origin) % $duration === 0);
                $slot = intdiv($pts - $origin, $duration);
                self::require($slot < $count && !isset($slots[$slot]));
                $slots[$slot] = true;
            }
            $packets[] = [$cursor, $pts, $duration, $size, $key];
            $remaining -= $size;
            $cursor += $duration;
        }
        self::require($remaining === 0);
        $presentationStart = $packets[0][1];
        self::require($expectedPresentationStart === null || $presentationStart === $expectedPresentationStart);
        return ['codec' => $this->codec, 'timescale' => $this->scale, 'startTicks' => $expectedStart,
            'presentationStartTicks' => $presentationStart, 'presentationEndTicks' => $presentationStart + ($cursor - $expectedStart),
            'packetTicks' => $cursor - $expectedStart, 'packets' => $packets];
    }

    /** Examine the first VCL NAL of a length-prefixed sample, not just the MP4 sync flag. */
    public static function checkIdr(string $data, int $pos, int $length, bool $hevc): void
    {
        $end = $pos + $length;
        while ($pos + 5 <= $end) {
            $size = unpack('N', $data, $pos)[1];
            $pos += 4;
            if ($size < ($hevc ? 2 : 1) || $size > $end - $pos) break;
            $header = ord($data[$pos]);
            $type = $hevc ? ($header >> 1) & 63 : $header & 31;
            if ($hevc ? in_array($type, [19, 20], true) : $type === 5) return;
            if ($hevc ? $type < 32 : $type < 6) break;
            $pos += $size;
        }
        throw new \UnexpectedValueException('Expected video IDR boundary.');
    }

    /** Controlled pipe layout only. The normal inspector validates all boxes after rebasing. */
    public static function rebasePipe(string $data, int $sequence, int $base): string
    {
        self::require(strlen($data) >= 80 && substr($data, 4, 4) === 'moof'
            && substr($data, 8, 16) === pack('Na4NN', 16, 'mfhd', 0, $sequence + 1)
            && substr($data, 28, 4) === 'traf' && substr($data, 32, 8) === pack('Na4', 28, 'tfhd')
            && substr($data, 60, 12) === pack('Na4N', 20, 'tfdt', 0x1000000));
        $local = unpack('J', $data, 72)[1];
        self::require($local >= 0 && $base >= 0 && $local <= ReleasePlan::MAX_SAFE - $base);
        return substr_replace($data, pack('J', $local + $base), 72, 8);
    }

    /** Only explicit 32-bit sizes and unique siblings. Never copy the media payload. */
    private static function boxes(string $bytes): array
    {
        $boxes = [];
        for ($offset = 0, $end = strlen($bytes); $offset < $end; $offset += $size) {
            $size = self::word($bytes, $offset);
            self::require($size >= 8 && $size <= $end - $offset && count($boxes) < 64);
            $type = substr($bytes, $offset + 4, 4);
            self::require(!isset($boxes[$type]));
            $boxes[$type] = $type === 'mdat' ? $size - 8 : substr($bytes, $offset + 8, $size - 8);
        }
        return $boxes;
    }

    private static function field(array $boxes, string $name): string
    {
        self::require(isset($boxes[$name]));
        return $boxes[$name];
    }

    private static function word(string $bytes, int $offset): int
    {
        self::require(strlen($bytes) >= $offset + 4);
        return unpack('N', $bytes, $offset)[1];
    }

    private static function require(bool $valid): void
    {
        if (!$valid) throw new \UnexpectedValueException('Unsupported or inconsistent fMP4 timeline.');
    }
}
