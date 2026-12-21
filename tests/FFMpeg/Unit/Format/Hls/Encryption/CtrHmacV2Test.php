<?php

namespace Tests\FFMpeg\Unit\Format\Hls\Encryption;

use FFMpeg\Format\Hls\Encryption\CtrHmacV2\Encryptor;
use FFMpeg\Format\Hls\Encryption\CtrHmacV2\InitVideoCodecValidator;
use FFMpeg\Format\Hls\Encryption\CtrHmacV2\KeyMaterial;
use FFMpeg\Format\Hls\Encryption\CtrHmacV2\MediaPlaylistPackager;
use PHPUnit\Framework\TestCase;

class CtrHmacV2Test extends TestCase
{
    private function vector(): array
    {
        return json_decode(file_get_contents(dirname(__DIR__, 6) . '/doc/vectors/CTR-HMAC-V2-001.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function material(array $vector): KeyMaterial
    {
        return new KeyMaterial($vector['fields']['assetIdDecimal'], $vector['fields']['keyId'], hex2bin($vector['inputs']['masterKeyHex']));
    }

    public function testFixedVectorMatchesByteForByteAndRoundTrips(): void
    {
        $vector = $this->vector();
        $clearRecords = array_map(static function (array $record): string { return hex2bin($record['hex']); }, $vector['inputs']['clearRecords']);
        $clear = implode('', $clearRecords);
        $object = (new Encryptor())->encryptRecords($clearRecords, $this->material($vector), $vector['fields']['shortEdgePixels'], $vector['fields']['segmentSequence'], hex2bin($vector['inputs']['contentIdHex']), hex2bin($vector['inputs']['baseCounterHex']));
        self::assertSame($vector['object']['hex'], bin2hex($object));
        self::assertSame($vector['object']['sha256'], hash('sha256', $object));
        self::assertSame($clear, (new Encryptor())->decrypt($object, $this->material($vector)));
    }

    public function testTamperedAndTruncatedObjectsFailClosed(): void
    {
        $vector = $this->vector();
        $object = hex2bin($vector['object']['hex']);
        $encryptor = new Encryptor();
        foreach ([0, 8, 16, 18, 20, 22, 40, 44, 64, 140, strlen($object) - 1] as $offset) {
            $tampered = $object;
            $tampered[$offset] = chr(ord($tampered[$offset]) ^ 1);
            try {
                $encryptor->decrypt($tampered, $this->material($vector));
                self::fail('Tampered V2 object must be rejected at byte ' . $offset);
            } catch (\UnexpectedValueException $expected) {
                self::assertNotSame('', $expected->getMessage());
            }
        }
        try {
            $encryptor->decrypt(substr($object, 0, -1), $this->material($vector));
            self::fail('Truncated V2 object must be rejected.');
        } catch (\UnexpectedValueException $expected) {
            self::assertStringContainsString('Truncated', $expected->getMessage());
        }
    }

    public function testUnsignedAssetIdAndCounterOverflowBoundaries(): void
    {
        self::assertSame('ffffffffffffffff', bin2hex(Encryptor::uint64be('18446744073709551615')));
        $this->expectException(\OverflowException::class);
        (new Encryptor())->encrypt(str_repeat('x', 17), new KeyMaterial('42', 7, str_repeat("\0", 32)), 720, 0, str_repeat("\0", 16), str_repeat("\xff", 16));
    }

    public function testMediaPlaylistPackagingRewritesUrisAndPreservesClearInitializationMap(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpffmpeg-ctr-v2-' . bin2hex(random_bytes(6));
        $source = $root . DIRECTORY_SEPARATOR . 'source';
        mkdir($source . DIRECTORY_SEPARATOR . '720p', 0700, true);
        $initAvc720 = $this->buildInitSegment(['vide' => ['avc1'], 'soun' => ['mp4a']]);
        $initAvc360 = $this->buildInitSegment(['vide' => ['avc1']]);
        $initHevc720 = $this->buildInitSegment(['vide' => ['hvc1'], 'soun' => ['mp4a']]);
        file_put_contents($source . DIRECTORY_SEPARATOR . '720p/init.mp4', $initAvc720);
        file_put_contents($source . DIRECTORY_SEPARATOR . '720p/seg.m4s', pack('N', 8) . 'moof' . pack('N', 9) . 'mdatx');
        file_put_contents($source . DIRECTORY_SEPARATOR . '720p/index.m3u8', "#EXTM3U\n#EXT-X-VERSION:7\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:5.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
        $output = $root . DIRECTORY_SEPARATOR . 'package';
        try {
            $result = (new MediaPlaylistPackager())->package($source . DIRECTORY_SEPARATOR . '720p/index.m3u8', $output, 'release-1', 'h264', 720, new KeyMaterial('42', 7, str_repeat("\x11", 32)));
            $playlist = file_get_contents($result['playlist']);
            self::assertStringContainsString('#EXT-X-MAP:URI="init.mp4"', $playlist);
            self::assertStringContainsString('#EXTINF:5.0,', $playlist);
            self::assertStringContainsString('#EXT-X-ENDLIST', $playlist);
            self::assertStringNotContainsString('#EXT-X-KEY:', $playlist);
            self::assertStringContainsString('/media/000000000000002a/7/release-1/h264/720/', $playlist);
            self::assertStringNotContainsString('.json', $playlist);
            self::assertSame($initAvc720, file_get_contents($output . '/init.mp4'));
            self::assertCount(1, $result['objects']);
            self::assertSame(substr(md5('42-720-0'), 0, 3) . '-00000.m4s', basename($result['objects'][0]));
            self::assertFileDoesNotExist($result['objects'][0] . '.json');
            self::assertSame(pack('N', 8) . 'moof' . pack('N', 9) . 'mdatx', (new Encryptor())->decrypt(file_get_contents($result['objects'][0]), new KeyMaterial('42', 7, str_repeat("\x11", 32))));

            mkdir($source . '/360p', 0700, true);
            file_put_contents($source . '/360p/init.mp4', $initAvc360);
            file_put_contents($source . '/360p/seg.m4s', pack('N', 8) . 'moof' . pack('N', 9) . 'mdatx');
            file_put_contents($source . '/360p/index.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:5.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
            mkdir($source . '/hevc-720p', 0700, true);
            file_put_contents($source . '/hevc-720p/init.mp4', $initHevc720);
            file_put_contents($source . '/hevc-720p/seg.m4s', pack('N', 8) . 'moof' . pack('N', 9) . 'mdatx');
            file_put_contents($source . '/hevc-720p/index.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:5.0,\nseg.m4s\n#EXT-X-ENDLIST\n");

            $multi = (new MediaPlaylistPackager())->packageRenditions([
                ['playlist' => $source . '/720p/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
                ['playlist' => $source . '/360p/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 360],
                ['playlist' => $source . '/hevc-720p/index.m3u8', 'videoCodec' => 'hevc', 'shortEdgePixels' => 720],
            ], $root . '/multi', 'release-2', new KeyMaterial('42', 7, str_repeat("\x11", 32)));
            self::assertCount(3, $multi['objects']);
            // Two codec groups (h264, hevc) and three leaves (h264/360, h264/720, hevc/720).
            self::assertCount(2, $multi['playlists']);
            self::assertCount(2, $multi['playlists']['h264']);
            self::assertCount(1, $multi['playlists']['hevc']);
            self::assertFileExists($multi['playlists']['h264'][360]);
            self::assertFileExists($multi['playlists']['h264'][720]);
            self::assertFileExists($multi['playlists']['hevc'][720]);
            self::assertFileExists($root . '/multi/media/000000000000002a/7/release-2/h264/360/' . substr(md5('42-360-0'), 0, 3) . '-00000.m4s');
            self::assertFileExists($root . '/multi/media/000000000000002a/7/release-2/h264/720/' . substr(md5('42-720-0'), 0, 3) . '-00000.m4s');
            self::assertFileExists($root . '/multi/media/000000000000002a/7/release-2/hevc/720/' . substr(md5('42-720-0'), 0, 3) . '-00000.m4s');

            $this->expectException(\InvalidArgumentException::class);
            (new MediaPlaylistPackager())->package($source . DIRECTORY_SEPARATOR . '720p/index.m3u8', $output, 'release-1', 'h264', 720, new KeyMaterial('42', 7, str_repeat("\x11", 32)));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testDuplicateCompositeKeyPreflightPrecedesMissingSourceAndStagingCreation(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpffmpeg-ctr-v2-dup-' . bin2hex(random_bytes(6));
        mkdir($root, 0700, true);
        $output = $root . DIRECTORY_SEPARATOR . 'multi-dup';
        try {
            try {
                (new MediaPlaylistPackager())->packageRenditions([
                    ['playlist' => $root . '/missing-first.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
                    ['playlist' => $root . '/second.m3u8', 'videoCodec' => 'hevc', 'shortEdgePixels' => 720],
                    ['playlist' => $root . '/dup-last.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
                ], $output, 'release-dup', new KeyMaterial('42', 7, str_repeat("\x11", 32)));
                self::fail('Duplicate composite key must be rejected.');
            } catch (\InvalidArgumentException $expected) {
                self::assertStringContainsString('h264', $expected->getMessage());
                self::assertStringContainsString('720', $expected->getMessage());
            }
            // Guarantee zero writes: neither output nor staging directory was created.
            self::assertSame([], array_values(array_diff(scandir($root) ?: [], ['.', '..'])));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testInitVideoCodecValidatorMatrix(): void
    {
        InitVideoCodecValidator::assertMatchesCodec($this->buildInitSegment(['vide' => ['avc1'], 'soun' => ['mp4a']]), 'h264');
        InitVideoCodecValidator::assertMatchesCodec($this->buildInitSegment(['vide' => ['hvc1'], 'soun' => ['mp4a']]), 'hevc');

        $invalidCases = [
            'hev1 rejected for hevc' => [$this->buildInitSegment(['vide' => ['hev1']]), 'hevc'],
            'avc3 rejected for h264' => [$this->buildInitSegment(['vide' => ['avc3']]), 'h264'],
            'hvc1 rejected for h264' => [$this->buildInitSegment(['vide' => ['hvc1']]), 'h264'],
            'avc1 rejected for hevc' => [$this->buildInitSegment(['vide' => ['avc1']]), 'hevc'],
            'unknown sample entry rejected' => [$this->buildInitSegment(['vide' => ['vp09']]), 'h264'],
            'no video track rejected' => [$this->buildInitSegment(['soun' => ['mp4a']]), 'h264'],
            'multiple sample descriptions rejected' => [$this->buildInitSegment(['vide' => ['avc1', 'avc1']]), 'h264'],
            'multiple video tracks rejected' => [$this->buildInitSegmentMultiVideo(['avc1', 'avc1']), 'h264'],
            'missing ftyp rejected' => [$this->box('moov', $this->buildTrackBox('vide', ['avc1'])), 'h264'],
            'empty avc1 entry rejected' => [$this->buildInitSegmentWithRawEntry('avc1', ''), 'h264'],
            'truncated hvc1 fixed fields rejected' => [$this->buildInitSegmentWithRawEntry('hvc1', str_repeat("\0", 40)), 'hevc'],
            'avc1 missing avcC rejected' => [$this->buildInitSegmentWithRawEntry('avc1', str_repeat("\0", 78)), 'h264'],
            'hvc1 missing hvcC rejected' => [$this->buildInitSegmentWithRawEntry('hvc1', str_repeat("\0", 78)), 'hevc'],
            'avc1 zeroed avcC rejected' => [$this->buildInitSegmentWithRawEntry('avc1', str_repeat("\0", 78) . $this->box('avcC', str_repeat("\0", 46))), 'h264'],
            'hvc1 zeroed hvcC rejected' => [$this->buildInitSegmentWithRawEntry('hvc1', str_repeat("\0", 78) . $this->box('hvcC', str_repeat("\0", 46))), 'hevc'],
            'avc1 truncated avcC SPS rejected' => [$this->buildInitSegmentWithRawEntry('avc1', str_repeat("\0", 78) . $this->box('avcC', "\x01\x64\x00\x1f\xff\xe1\x00\x10\x67")), 'h264'],
            'hvc1 truncated hvcC NALU rejected' => [$this->buildInitSegmentWithRawEntry('hvc1', str_repeat("\0", 78) . $this->box('hvcC', "\x01" . str_repeat("\0", 21) . "\x01\x20\x00\x01\x00\x10\x40")), 'hevc'],
            'malformed track missing mdia rejected' => [$this->box('ftyp', 'isom' . pack('N', 512) . 'isomiso6') . $this->box('moov', $this->box('trak', '')), 'h264'],
            'truncated init rejected' => ['not-an-mp4', 'h264'],
        ];

        foreach ($invalidCases as $label => [$bytes, $codec]) {
            try {
                InitVideoCodecValidator::assertMatchesCodec($bytes, $codec);
                self::fail('Expected rejection: ' . $label);
            } catch (\UnexpectedValueException $expected) {
                self::assertNotSame('', $expected->getMessage());
            }
        }

        foreach (['H264', 'av1', 'hevc-720', ''] as $badCodec) {
            try {
                InitVideoCodecValidator::assertSupportedCodec($badCodec);
                self::fail('Expected unsupported codec rejection: ' . $badCodec);
            } catch (\InvalidArgumentException $expected) {
                self::assertNotSame('', $expected->getMessage());
            }
        }
    }

    public function testMediaSequenceFilenameBoundariesAndOverflow(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpffmpeg-ctr-v2-seq-' . bin2hex(random_bytes(6));
        $source = $root . DIRECTORY_SEPARATOR . 'source';
        mkdir($source, 0700, true);
        file_put_contents($source . '/init.mp4', $this->buildInitSegment(['vide' => ['avc1']]));
        file_put_contents($source . '/seg.m4s', pack('N', 8) . 'moof');
        $packager = new MediaPlaylistPackager();
        $material = new KeyMaterial('42', 7, str_repeat("\x22", 32));
        try {
            foreach ([17 => '00017', 65535 => '65535'] as $sequence => $filenameSequence) {
                file_put_contents($source . '/index.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:$sequence\n#EXTINF:5.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
                $result = $packager->package($source . '/index.m3u8', $root . '/out-' . $sequence, 'release-boundary-' . $sequence, 'h264', 720, $material);
                self::assertSame(substr(md5('42-720-' . $sequence), 0, 3) . '-' . $filenameSequence . '.m4s', basename($result['objects'][0]));
            }
            file_put_contents($source . '/index.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:65536\n#EXTINF:5.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
            $this->expectException(\OutOfRangeException::class);
            $packager->package($source . '/index.m3u8', $root . '/out-overflow', 'release-overflow', 'h264', 720, $material);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testSingleFilePackagingAndByteRangeContiguity(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpffmpeg-ctr-v2-sf-' . bin2hex(random_bytes(6));
        $source = $root . DIRECTORY_SEPARATOR . 'source';
        mkdir($source, 0700, true);
        $init = $this->buildInitSegment(['vide' => ['avc1'], 'soun' => ['mp4a']]);
        $seg1 = pack('N', 8) . 'moof' . pack('N', 12) . 'mdat1234';
        $seg2 = pack('N', 8) . 'moof' . pack('N', 14) . 'mdatabcdef';
        file_put_contents($source . '/init.mp4', $init);
        file_put_contents($source . '/seg1.m4s', $seg1);
        file_put_contents($source . '/seg2.m4s', $seg2);
        file_put_contents($source . '/index.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:4.0,\nseg1.m4s\n#EXTINF:4.0,\nseg2.m4s\n#EXT-X-ENDLIST\n");

        $material = new KeyMaterial('42', 7, str_repeat("\x33", 32));
        $packager = new MediaPlaylistPackager();
        $encryptor = new Encryptor();
        $output = $root . DIRECTORY_SEPARATOR . 'single';
        try {
            $result = $packager->packageSingleFile($source . '/index.m3u8', $output, 'release-sf-1', 'h264', 720, $material);
            self::assertCount(1, $result['objects']);
            self::assertSame('stream.m4s', basename($result['objects'][0]));
            self::assertFileDoesNotExist($output . '/init.mp4');
            self::assertFileDoesNotExist($result['objects'][0] . '.json');

            $expectedUri = '/media/000000000000002a/7/release-sf-1/h264/720/stream.m4s';
            $playlist = file_get_contents($result['playlist']);
            self::assertStringContainsString('#EXT-X-VERSION:7', $playlist);
            self::assertSame(1, preg_match('/#EXT-X-MAP:URI="([^"]+)",BYTERANGE="(\d+)@(\d+)"/', $playlist, $mapMatch));
            self::assertSame($expectedUri, $mapMatch[1]);
            $initLen = (int) $mapMatch[2];
            $initOff = (int) $mapMatch[3];
            self::assertSame(0, $initOff);

            self::assertSame(2, preg_match_all('/#EXT-X-BYTERANGE:(\d+)@(\d+)\R([^\r\n]+)/', $playlist, $segMatches, PREG_SET_ORDER));
            $streamBytes = file_get_contents($result['objects'][0]);
            $fileSize = strlen($streamBytes);
            self::assertSame($init, $encryptor->decrypt(substr($streamBytes, $initOff, $initLen), $material));

            $expectedOffset = $initLen;
            foreach ([$seg1, $seg2] as $i => $clearSeg) {
                $len = (int) $segMatches[$i][1];
                $off = (int) $segMatches[$i][2];
                $uri = $segMatches[$i][3];
                self::assertSame($expectedUri, $uri);
                self::assertSame($expectedOffset, $off);
                self::assertSame($clearSeg, $encryptor->decrypt(substr($streamBytes, $off, $len), $material));
                $expectedOffset += $len;
            }
            // Exclusive final endpoint equals physical file size (last byte index is fileSize - 1).
            self::assertSame($fileSize, $expectedOffset);

            // Preserve higher EXT-X-VERSION from source playlist.
            file_put_contents($source . '/index-v8.m3u8', "#EXTM3U\n#EXT-X-VERSION:8\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:4.0,\nseg1.m4s\n#EXT-X-ENDLIST\n");
            $v8Result = $packager->packageSingleFile($source . '/index-v8.m3u8', $root . '/single-v8', 'release-sf-v8', 'h264', 720, $material);
            self::assertStringContainsString('#EXT-X-VERSION:8', file_get_contents($v8Result['playlist']));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testSingleFileRenditionsDirectStagingAndFailureCleanup(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpffmpeg-ctr-v2-sfr-' . bin2hex(random_bytes(6));
        $source = $root . DIRECTORY_SEPARATOR . 'source';
        foreach (['h264-360', 'h264-720', 'hevc-720', 'hev1-bad'] as $dir) {
            mkdir($source . '/' . $dir, 0700, true);
            file_put_contents($source . '/' . $dir . '/seg.m4s', pack('N', 8) . 'moof' . pack('N', 9) . 'mdatx');
            file_put_contents($source . '/' . $dir . '/index.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
        }
        file_put_contents($source . '/h264-360/init.mp4', $this->buildInitSegment(['vide' => ['avc1']]));
        file_put_contents($source . '/h264-720/init.mp4', $this->buildInitSegment(['vide' => ['avc1']]));
        file_put_contents($source . '/hevc-720/init.mp4', $this->buildInitSegment(['vide' => ['hvc1']]));
        file_put_contents($source . '/hev1-bad/init.mp4', $this->buildInitSegment(['vide' => ['hev1']]));

        $material = new KeyMaterial('42', 7, str_repeat("\x44", 32));
        $packager = new MediaPlaylistPackager();
        try {
            $multi = $packager->packageSingleFileRenditions([
                ['playlist' => $source . '/h264-360/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 360],
                ['playlist' => $source . '/h264-720/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
                ['playlist' => $source . '/hevc-720/index.m3u8', 'videoCodec' => 'hevc', 'shortEdgePixels' => 720],
            ], $root . '/multi-sf', 'release-sfr-1', $material);

            self::assertCount(3, $multi['objects']);
            self::assertCount(2, $multi['playlists']);
            self::assertCount(2, $multi['playlists']['h264']);
            self::assertCount(1, $multi['playlists']['hevc']);
            foreach ($multi['objects'] as $obj) {
                self::assertSame('stream.m4s', basename($obj));
                self::assertStringNotContainsString('.staging-', $obj);
                self::assertFileExists($obj);
            }
            self::assertFileExists($root . '/multi-sf/media/000000000000002a/7/release-sfr-1/h264/360/stream.m4s');
            self::assertFileExists($root . '/multi-sf/media/000000000000002a/7/release-sfr-1/h264/720/stream.m4s');
            self::assertFileExists($root . '/multi-sf/media/000000000000002a/7/release-sfr-1/hevc/720/stream.m4s');

            // Failure in the second rendition (hev1) must remove staging and not publish rendition one.
            $failedOutput = $root . '/multi-sf-fail';
            try {
                $packager->packageSingleFileRenditions([
                    ['playlist' => $source . '/h264-720/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
                    ['playlist' => $source . '/hev1-bad/index.m3u8', 'videoCodec' => 'hevc', 'shortEdgePixels' => 720],
                ], $failedOutput, 'release-sfr-fail', $material);
                self::fail('hev1 second rendition must fail.');
            } catch (\UnexpectedValueException $expected) {
                self::assertStringContainsString('hev1', $expected->getMessage());
            }
            self::assertFileDoesNotExist($failedOutput);
            self::assertSame([], glob($failedOutput . '.staging-*') ?: []);

            // An empty second segment passes path preflight but fails during encryption.
            file_put_contents($source . '/h264-720/seg.m4s', '');
            $batch = [
                ['playlist' => $source . '/h264-360/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 360],
                ['playlist' => $source . '/h264-720/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
            ];
            try {
                $packager->packageSingleFileRenditions($batch, $failedOutput, 'release-empty', $material);
                self::fail('Empty second segment must abort publication.');
            } catch (\InvalidArgumentException $expected) {
                self::assertStringContainsString('empty media object', $expected->getMessage());
            }
            self::assertDirectoryDoesNotExist($failedOutput);
            self::assertSame([], glob($failedOutput . '.staging-*') ?: []);
            $published = array_map('sha1_file', $multi['objects']);
            try {
                $packager->packageSingleFileRenditions($batch, $root . '/multi-sf', 'release-sfr-1', $material);
                self::fail('Published output must not be overwritten.');
            } catch (\InvalidArgumentException $expected) {
                self::assertStringContainsString('already exist', $expected->getMessage());
            }
            self::assertSame($published, array_map('sha1_file', $multi['objects']));

            // Trailing duplicate composite key fails before reading missing first source (zero writes).
            $dupRoot = $root . '/dup-check';
            mkdir($dupRoot, 0700, true);
            try {
                $packager->packageSingleFileRenditions([
                    ['playlist' => $dupRoot . '/missing.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
                    ['playlist' => $source . '/hevc-720/index.m3u8', 'videoCodec' => 'hevc', 'shortEdgePixels' => 720],
                    ['playlist' => $source . '/h264-720/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
                ], $dupRoot . '/out', 'release-sfr-dup', $material);
                self::fail('Duplicate composite key must fail preflight.');
            } catch (\InvalidArgumentException $expected) {
                self::assertStringContainsString('h264', $expected->getMessage());
                self::assertStringContainsString('720', $expected->getMessage());
            }
            self::assertSame([], array_values(array_diff(scandir($dupRoot) ?: [], ['.', '..'])));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testSingleFileMediaSequenceBoundariesAndRejections(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpffmpeg-ctr-v2-sf-seq-' . bin2hex(random_bytes(6));
        $source = $root . DIRECTORY_SEPARATOR . 'source';
        mkdir($source, 0700, true);
        file_put_contents($source . '/init.mp4', $this->buildInitSegment(['vide' => ['avc1']]));
        file_put_contents($source . '/seg.m4s', pack('N', 8) . 'moof');
        $packager = new MediaPlaylistPackager();
        $material = new KeyMaterial('42', 7, str_repeat("\x55", 32));
        try {
            // Start 17 and 65534 (single segment) succeed; EXT-X-MEDIA-SEQUENCE preserved.
            foreach ([17, 65534] as $seq) {
                file_put_contents($source . '/ok.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:$seq\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
                $res = $packager->packageSingleFile($source . '/ok.m3u8', $root . '/ok-' . $seq, 'release-ok-' . $seq, 'h264', 720, $material);
                self::assertStringContainsString('#EXT-X-MEDIA-SEQUENCE:' . $seq, file_get_contents($res['playlist']));
            }

            // 65534 with two segments overflows into reserved init sequence 65535.
            file_put_contents($source . '/overflow2.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:65534\n#EXTINF:4.0,\nseg.m4s\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
            try {
                $packager->packageSingleFile($source . '/overflow2.m3u8', $root . '/ov2', 'release-ov2', 'h264', 720, $material);
                self::fail('65534 with 2 segments must overflow.');
            } catch (\OutOfRangeException $expected) {
                self::assertStringContainsString('65534', $expected->getMessage());
            }

            // 65535 with one segment is reserved for init in single-file mode.
            file_put_contents($source . '/overflow1.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:65535\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
            try {
                $packager->packageSingleFile($source . '/overflow1.m3u8', $root . '/ov1', 'release-ov1', 'h264', 720, $material);
                self::fail('65535 must be rejected in single-file mode.');
            } catch (\OutOfRangeException $expected) {
                self::assertStringContainsString('65534', $expected->getMessage());
            }

            // Multi-file mode must also reject missing EXT-X-MAP before first segment (C14).
            $noMapRoot = $root . '/no-map-multi';
            mkdir($noMapRoot, 0700, true);
            file_put_contents($source . '/no-map-multi.m3u8', "#EXTM3U\n#EXTINF:5.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
            try {
                $packager->package($source . '/no-map-multi.m3u8', $noMapRoot . '/out', 'release-no-map', 'h264', 720, $material);
                self::fail('Multi-file missing MAP must be rejected.');
            } catch (\UnexpectedValueException $expected) {
                self::assertStringContainsString('EXT-X-MAP', $expected->getMessage());
            }
            self::assertFileDoesNotExist($noMapRoot . '/out');

            // Reject invalid, duplicate, and late EXT-X-MEDIA-SEQUENCE tags (B19).
            $badSeqPlaylists = [
                'negative' => ["#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:-1\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n", \InvalidArgumentException::class],
                'empty' => ["#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n", \InvalidArgumentException::class],
                'non-decimal' => ["#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:abc\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n", \InvalidArgumentException::class],
                'duplicate' => ["#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:17\n#EXT-X-MEDIA-SEQUENCE:19\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n", \UnexpectedValueException::class],
                'late' => ["#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-MEDIA-SEQUENCE:17\n#EXT-X-ENDLIST\n", \UnexpectedValueException::class],
            ];
            foreach ($badSeqPlaylists as $label => [$content, $exceptionClass]) {
                $path = $source . '/badseq-' . md5($label) . '.m3u8';
                file_put_contents($path, $content);
                try {
                    $packager->packageSingleFile($path, $root . '/badseq-' . md5($label), 'release-badseq', 'h264', 720, $material);
                    self::fail('Expected sequence rejection: ' . $label);
                } catch (\Throwable $error) {
                    self::assertInstanceOf($exceptionClass, $error, $label);
                }
            }

            // B20: invalid last rendition performs zero writes (no staging directory created).
            $zeroWriteDir = $root . '/b20-zero-write';
            mkdir($zeroWriteDir, 0700, true);
            file_put_contents($source . '/valid-b20.m3u8', "#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n");
            try {
                $packager->packageSingleFileRenditions([
                    ['playlist' => $source . '/valid-b20.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
                    ['playlist' => $zeroWriteDir . '/missing-last.m3u8', 'videoCodec' => 'hevc', 'shortEdgePixels' => 720],
                ], $zeroWriteDir . '/out', 'release-b20', $material);
                self::fail('Missing last rendition must fail.');
            } catch (\InvalidArgumentException $expected) {
                self::assertStringContainsString('existing local file', $expected->getMessage());
            }
            self::assertSame([], array_values(array_diff(scandir($zeroWriteDir) ?: [], ['.', '..'])));

            // Reject source BYTERANGE, MAP BYTERANGE, missing MAP, and late MAP.
            $badPlaylists = [
                'source media BYTERANGE' => ["#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:4.0,\n#EXT-X-BYTERANGE:12@0\nseg.m4s\n#EXT-X-ENDLIST\n", \InvalidArgumentException::class],
                'source MAP BYTERANGE' => ["#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\",BYTERANGE=\"12@0\"\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n", \InvalidArgumentException::class],
                'missing MAP' => ["#EXTM3U\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-ENDLIST\n", \UnexpectedValueException::class],
                'late MAP' => ["#EXTM3U\n#EXTINF:4.0,\nseg.m4s\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-ENDLIST\n", \UnexpectedValueException::class],
            ];
            foreach ($badPlaylists as $label => [$content, $exceptionClass]) {
                $path = $source . '/bad-' . md5($label) . '.m3u8';
                file_put_contents($path, $content);
                try {
                    $packager->packageSingleFile($path, $root . '/bad-' . md5($label), 'release-bad', 'h264', 720, $material);
                    self::fail('Expected rejection: ' . $label);
                } catch (\Throwable $error) {
                    self::assertInstanceOf($exceptionClass, $error, $label);
                }
            }
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * Build a structurally valid minimal fMP4 init segment for unit tests.
     *
     * @param array<string,array<int,string>> $tracks Map of handler_type (`vide`/`soun`) to sample entry FourCC list.
     */
    private function buildInitSegment(array $tracks): string
    {
        $moovPayload = '';
        foreach ($tracks as $handler => $entries) {
            $moovPayload .= $this->buildTrackBox($handler, $entries);
        }

        return $this->box('ftyp', 'isom' . pack('N', 512) . 'isomiso6')
            . $this->box('moov', $moovPayload);
    }

    /**
     * @param array<int,string> $sampleEntries
     */
    private function buildInitSegmentMultiVideo(array $sampleEntries): string
    {
        $moovPayload = '';
        foreach ($sampleEntries as $entry) {
            $moovPayload .= $this->buildTrackBox('vide', [$entry]);
        }

        return $this->box('ftyp', 'isom' . pack('N', 512) . 'isomiso6')
            . $this->box('moov', $moovPayload);
    }

    /**
     * Build a track box whose video sample entry carries the 78-byte VisualSampleEntry
     * header and a matching avcC/hvcC child box (C15, C16).
     *
     * @param array<int,string> $sampleEntries
     */
    private function buildTrackBox(string $handlerType, array $sampleEntries): string
    {
        $entriesBytes = '';
        foreach ($sampleEntries as $fourCc) {
            if ($handlerType === 'vide' && $fourCc === 'avc1') {
                // Minimal structurally valid AVCDecoderConfigurationRecord (version=1, 1 SPS of 1B, 1 PPS of 1B).
                $avcC = "\x01\x64\x00\x1f\xff\xe1\x00\x01\x67\x01\x00\x01\x68";
                $entriesBytes .= $this->box($fourCc, str_repeat("\0", 78) . $this->box('avcC', $avcC));
            } elseif ($handlerType === 'vide' && $fourCc === 'hvc1') {
                // Minimal structurally valid HEVCDecoderConfigurationRecord (version=1, 1 array with 1 NALU of 1B).
                $hvcC = "\x01" . str_repeat("\0", 21) . "\x01\x20\x00\x01\x00\x01\x40";
                $entriesBytes .= $this->box($fourCc, str_repeat("\0", 78) . $this->box('hvcC', $hvcC));
            } elseif ($handlerType === 'vide') {
                $entriesBytes .= $this->box($fourCc, str_repeat("\0", 78));
            } else {
                $entriesBytes .= $this->box($fourCc, str_repeat("\0", 8));
            }
        }
        $hdlr = $this->box('hdlr', "\0\0\0\0" . "\0\0\0\0" . $handlerType . str_repeat("\0", 12));
        $stsd = $this->box('stsd', "\0\0\0\0" . pack('N', count($sampleEntries)) . $entriesBytes);
        $stbl = $this->box('stbl', $stsd);
        $minf = $this->box('minf', $stbl);
        $mdia = $this->box('mdia', $hdlr . $minf);

        return $this->box('trak', $mdia);
    }

    private function buildInitSegmentWithRawEntry(string $fourCc, string $entryPayload): string
    {
        $hdlr = $this->box('hdlr', "\0\0\0\0" . "\0\0\0\0" . 'vide' . str_repeat("\0", 12));
        $stsd = $this->box('stsd', "\0\0\0\0" . pack('N', 1) . $this->box($fourCc, $entryPayload));
        $trak = $this->box('trak', $this->box('mdia', $hdlr . $this->box('minf', $this->box('stbl', $stsd))));

        return $this->box('ftyp', 'isom' . pack('N', 512) . 'isomiso6')
            . $this->box('moov', $trak);
    }

    private function box(string $type, string $payload): string
    {
        return pack('N', 8 + strlen($payload)) . $type . $payload;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) return;
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) $this->removeDirectory($path); else unlink($path);
        }
        rmdir($directory);
    }
}
