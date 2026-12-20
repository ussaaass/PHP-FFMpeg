<?php

namespace FFMpeg\Format\Hls\Encryption\CtrHmacV2;

/**
 * Validates that a CTR-HMAC V2 fMP4 init segment contains exactly one video track
 * with a single sample description entry matching the declared V2 video codec.
 *
 * Scoped strictly to V2 packaging contracts: accepts only `h264 -> avc1` and
 * `hevc -> hvc1`. Does not infer codecs, rewrite tags, or affect non-V2 outputs.
 */
final class InitVideoCodecValidator
{
    public const ALLOWED_SAMPLE_ENTRIES = [
        'h264' => 'avc1',
        'hevc' => 'hvc1',
    ];

    /**
     * Validate that `$videoCodec` is an exact lowercase V2 whitelist literal.
     */
    public static function assertSupportedCodec(string $videoCodec): void
    {
        if (!array_key_exists($videoCodec, self::ALLOWED_SAMPLE_ENTRIES)) {
            throw new \InvalidArgumentException(
                sprintf('Unsupported V2 videoCodec "%s"; expected one of: %s.', $videoCodec, implode(', ', array_keys(self::ALLOWED_SAMPLE_ENTRIES)))
            );
        }
    }

    /**
     * Parse the MP4 box hierarchy of an init segment and assert its sole video
     * track sample entry matches the required entry for `$videoCodec`.
     */
    public static function assertMatchesCodec(string $initBytes, string $videoCodec): void
    {
        self::assertSupportedCodec($videoCodec);
        $expectedEntry = self::ALLOWED_SAMPLE_ENTRIES[$videoCodec];

        if ($initBytes === '') {
            throw new \UnexpectedValueException('The initialization segment is empty.');
        }

        $topBoxes = self::parseBoxes($initBytes, 0, strlen($initBytes));
        $moovBoxes = self::findBoxes($topBoxes, 'moov');
        if (count($moovBoxes) !== 1) {
            throw new \UnexpectedValueException(
                sprintf('The initialization segment must contain exactly one moov box (found %d).', count($moovBoxes))
            );
        }

        $moov = $moovBoxes[0];
        $tracks = self::findBoxes(self::parseBoxes($initBytes, $moov['payloadStart'], $moov['end']), 'trak');
        $videoSampleEntries = [];

        foreach ($tracks as $track) {
            $mdiaBoxes = self::findBoxes(self::parseBoxes($initBytes, $track['payloadStart'], $track['end']), 'mdia');
            if (count($mdiaBoxes) !== 1) {
                continue;
            }
            $mdia = $mdiaBoxes[0];
            $mdiaChildren = self::parseBoxes($initBytes, $mdia['payloadStart'], $mdia['end']);
            $hdlrBoxes = self::findBoxes($mdiaChildren, 'hdlr');
            if (count($hdlrBoxes) !== 1) {
                continue;
            }

            $handlerType = self::readHandlerType($initBytes, $hdlrBoxes[0]);
            if ($handlerType !== 'vide') {
                // Ignore independent non-video tracks (e.g., audio `soun`, subtitles `subt`).
                continue;
            }

            $videoSampleEntries[] = self::readVideoSampleEntries($initBytes, $mdiaChildren);
        }

        if (count($videoSampleEntries) !== 1) {
            throw new \UnexpectedValueException(
                sprintf('The V2 initialization segment must contain exactly one video track (found %d).', count($videoSampleEntries))
            );
        }

        $entries = $videoSampleEntries[0];
        if (count($entries) !== 1) {
            throw new \UnexpectedValueException(
                sprintf('The V2 video track must contain exactly one sample description entry (found %d).', count($entries))
            );
        }

        $actualEntry = $entries[0];
        if ($actualEntry !== $expectedEntry) {
            throw new \UnexpectedValueException(
                sprintf(
                    'Init video sample entry "%s" does not match declared V2 videoCodec "%s" (expected "%s").',
                    $actualEntry,
                    $videoCodec,
                    $expectedEntry
                )
            );
        }
    }

    /**
     * @return array<int,array{type:string,payloadStart:int,end:int}>
     */
    private static function parseBoxes(string $bytes, int $start, int $end): array
    {
        $boxes = [];
        $offset = $start;
        while ($offset < $end) {
            if ($offset + 8 > $end) {
                throw new \UnexpectedValueException('Truncated MP4 box header in initialization segment.');
            }
            $size = self::readUint32($bytes, $offset);
            $type = substr($bytes, $offset + 4, 4);
            $headerSize = 8;

            if ($size === 1) {
                if ($offset + 16 > $end) {
                    throw new \UnexpectedValueException(sprintf('Truncated 64-bit MP4 box header for "%s".', $type));
                }
                $hi = self::readUint32($bytes, $offset + 8);
                $lo = self::readUint32($bytes, $offset + 12);
                if ($hi > (PHP_INT_MAX >> 32)) {
                    throw new \UnexpectedValueException(sprintf('MP4 box "%s" size exceeds platform integer range.', $type));
                }
                $size = ($hi << 32) | $lo;
                $headerSize = 16;
            } elseif ($size === 0) {
                $size = $end - $offset;
            }

            if ($size < $headerSize || $offset + $size > $end) {
                throw new \UnexpectedValueException(sprintf('Invalid or truncated MP4 box size for "%s".', $type));
            }

            $boxes[] = [
                'type' => $type,
                'payloadStart' => $offset + $headerSize,
                'end' => $offset + $size,
            ];
            $offset += $size;
        }

        return $boxes;
    }

    /**
     * @param array<int,array{type:string,payloadStart:int,end:int}> $boxes
     * @return array<int,array{type:string,payloadStart:int,end:int}>
     */
    private static function findBoxes(array $boxes, string $type): array
    {
        return array_values(array_filter($boxes, static function (array $box) use ($type): bool {
            return $box['type'] === $type;
        }));
    }

    /**
     * @param array{type:string,payloadStart:int,end:int} $hdlr
     */
    private static function readHandlerType(string $bytes, array $hdlr): string
    {
        // FullBox header (4 bytes) + pre_defined (4 bytes) + handler_type (4 bytes) = 12 bytes.
        if ($hdlr['payloadStart'] + 12 > $hdlr['end']) {
            throw new \UnexpectedValueException('Truncated MP4 hdlr box in initialization segment.');
        }

        return substr($bytes, $hdlr['payloadStart'] + 8, 4);
    }

    /**
     * @param array<int,array{type:string,payloadStart:int,end:int}> $mdiaChildren
     * @return array<int,string>
     */
    private static function readVideoSampleEntries(string $bytes, array $mdiaChildren): array
    {
        $minfBoxes = self::findBoxes($mdiaChildren, 'minf');
        if (count($minfBoxes) !== 1) {
            throw new \UnexpectedValueException('Video track must contain exactly one minf box.');
        }
        $stblBoxes = self::findBoxes(self::parseBoxes($bytes, $minfBoxes[0]['payloadStart'], $minfBoxes[0]['end']), 'stbl');
        if (count($stblBoxes) !== 1) {
            throw new \UnexpectedValueException('Video track must contain exactly one stbl box.');
        }
        $stsdBoxes = self::findBoxes(self::parseBoxes($bytes, $stblBoxes[0]['payloadStart'], $stblBoxes[0]['end']), 'stsd');
        if (count($stsdBoxes) !== 1) {
            throw new \UnexpectedValueException('Video track must contain exactly one stsd box.');
        }

        $stsd = $stsdBoxes[0];
        // FullBox header (4 bytes) + entry_count uint32 (4 bytes) = 8 bytes.
        if ($stsd['payloadStart'] + 8 > $stsd['end']) {
            throw new \UnexpectedValueException('Truncated MP4 stsd box in video track.');
        }

        $entryCount = self::readUint32($bytes, $stsd['payloadStart'] + 4);
        $entries = self::parseBoxes($bytes, $stsd['payloadStart'] + 8, $stsd['end']);
        if ($entryCount !== count($entries)) {
            throw new \UnexpectedValueException(
                sprintf('Video stsd entry_count (%d) does not match parsed sample entry count (%d).', $entryCount, count($entries))
            );
        }

        return array_map(static function (array $entry): string {
            return $entry['type'];
        }, $entries);
    }

    private static function readUint32(string $bytes, int $offset): int
    {
        $parts = unpack('Nvalue', substr($bytes, $offset, 4));
        if ($parts === false || !isset($parts['value'])) {
            throw new \UnexpectedValueException('Unable to read unsigned 32-bit MP4 field.');
        }

        return (int) $parts['value'];
    }
}
