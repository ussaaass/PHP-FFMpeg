<?php

namespace FFMpeg\Format\Hls\Encryption\CtrHmacV2;

/** Packages one completed local fMP4 VOD media playlist without sidecars. */
final class MediaPlaylistPackager
{
    public const INIT_SEGMENT_SEQUENCE = 65535;
    public const SINGLE_FILE_MAX_MEDIA_SEQUENCE = 65534;

    private $encryptor;

    public function __construct(?Encryptor $encryptor = null)
    {
        $this->encryptor = $encryptor ?: new Encryptor();
    }

    /**
     * @return array{playlist:string,objects:array<int,string>}
     */
    public function package(string $sourcePlaylist, string $outputRoot, string $versionId, string $videoCodec, int $shortEdgePixels, KeyMaterial $keyMaterial): array
    {
        $sourcePlaylist = realpath($sourcePlaylist) ?: '';
        if ($sourcePlaylist === '' || !is_file($sourcePlaylist)) throw new \InvalidArgumentException('The source media playlist must be an existing local file.');
        if ($versionId === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $versionId) || $versionId === '.' || $versionId === '..') throw new \InvalidArgumentException('versionId must be a safe single path component.');
        InitVideoCodecValidator::assertSupportedCodec($videoCodec);
        if ($shortEdgePixels < 1 || $shortEdgePixels > 65535) throw new \InvalidArgumentException('shortEdgePixels must be between 1 and 65535.');
        if (file_exists($outputRoot)) throw new \InvalidArgumentException('The package output root must not already exist.');
        $parent = realpath(dirname($outputRoot));
        if ($parent === false || !is_dir($parent)) throw new \InvalidArgumentException('The output parent directory must already exist.');
        $finalOutputRoot = $parent . DIRECTORY_SEPARATOR . basename($outputRoot);
        $outputRoot = $finalOutputRoot . '.staging-' . bin2hex(random_bytes(8));
        if (!mkdir($outputRoot, 0700)) throw new \RuntimeException('Unable to create a staging package directory.');
        try {
        $sourceRoot = dirname($sourcePlaylist);
        $lines = file($sourcePlaylist, FILE_IGNORE_NEW_LINES);
        if ($lines === false || $lines === [] || trim($lines[0]) !== '#EXTM3U') throw new \UnexpectedValueException('Invalid HLS media playlist.');

        $mediaSequence = 0;
        $hasEndList = false;
        $hasExtInf = false;
        $hasValidatedMap = false;
        $segmentSequence = null;
        $rewritten = [];
        $objects = [];
        $assetHex = self::assetIdHex($keyMaterial->getAssetId());
        $prefix = 'media/' . $assetHex . '/' . $keyMaterial->getKeyId() . '/' . $versionId . '/' . $videoCodec . '/' . $shortEdgePixels . '/';

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (preg_match('/^#EXT-X-MEDIA-SEQUENCE:(\d+)$/', $trimmed, $matches)) {
                $mediaSequence = (int) $matches[1];
                $segmentSequence = $mediaSequence;
            }
            if ($trimmed === '#EXT-X-ENDLIST') $hasEndList = true;
            if (strpos($trimmed, '#EXTINF:') === 0) $hasExtInf = true;

            if (strpos($trimmed, '#EXT-X-MAP:') === 0) {
                $mapUri = self::attribute($trimmed, 'URI');
                $mapSource = self::resolveLocal($sourceRoot, $mapUri);
                $mapBytes = file_get_contents($mapSource);
                if ($mapBytes === false) throw new \RuntimeException('Unable to read the initialization segment.');
                InitVideoCodecValidator::assertMatchesCodec($mapBytes, $videoCodec);
                $hasValidatedMap = true;
                $mapRelative = self::relativeUri($sourceRoot, $mapSource);
                $mapTarget = $outputRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $mapRelative);
                self::writeExclusive($mapTarget, $mapBytes);
                $line = preg_replace('/URI="[^"]*"/', 'URI="' . addcslashes($mapRelative, "\\\"") . '"', $line, 1);
            } elseif ($trimmed !== '' && $trimmed[0] !== '#') {
                if (!$hasValidatedMap) throw new \UnexpectedValueException('Multi-file V2 playlists must declare a valid EXT-X-MAP before the first media segment.');
                if ($segmentSequence === null) $segmentSequence = 0;
                if (!$hasExtInf) throw new \UnexpectedValueException('Each media object URI must follow an EXTINF line.');
                if ($segmentSequence > 65535) throw new \OutOfRangeException('The rendition has more than 65536 media segments.');
                $source = self::resolveLocal($sourceRoot, $trimmed);
                $name = substr(md5($keyMaterial->getAssetId() . '-' . $shortEdgePixels . '-' . $segmentSequence), 0, 3) . '-' . str_pad((string) $segmentSequence, 5, '0', STR_PAD_LEFT) . '.m4s';
                $relative = $prefix . $name;
                $target = $outputRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true) && !is_dir(dirname($target))) throw new \RuntimeException('Unable to create encrypted object directory.');
                $input = fopen($source, 'rb');
                $destination = @fopen($target, 'xb');
                if ($input === false || $destination === false) {
                    if (is_resource($input)) fclose($input);
                    if (is_resource($destination)) fclose($destination);
                    throw new \RuntimeException('Unable to open a source segment or create its encrypted output.');
                }
                try {
                    $this->encryptor->encryptStream($input, $destination, $keyMaterial, $shortEdgePixels, $segmentSequence);
                } catch (\Throwable $error) {
                    fclose($input);
                    fclose($destination);
                    @unlink($target);
                    throw $error;
                }
                fclose($input);
                fclose($destination);
                $line = '/' . $relative;
                $objects[] = $target;
                ++$segmentSequence;
                $hasExtInf = false;
            }
            $rewritten[] = $line;
        }
        if (!$hasEndList || $hasExtInf || $objects === []) throw new \UnexpectedValueException('Only complete non-empty VOD playlists ending in EXT-X-ENDLIST can be packaged.');

        $playlistRelative = self::relativeUri($sourceRoot, $sourcePlaylist);
        $playlistTarget = $outputRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $playlistRelative);
        self::writeExclusive($playlistTarget, implode("\n", $rewritten) . "\n");
        if (file_exists($finalOutputRoot) || !rename($outputRoot, $finalOutputRoot)) throw new \RuntimeException('Unable to publish the immutable package output.');
        return [
            'playlist' => str_replace($outputRoot, $finalOutputRoot, $playlistTarget),
            'objects' => array_map(static function (string $path) use ($outputRoot, $finalOutputRoot): string { return str_replace($outputRoot, $finalOutputRoot, $path); }, $objects),
        ];
        } catch (\Throwable $error) {
            self::removeDirectory($outputRoot);
            throw $error;
        }
    }

    /**
     * Package all video renditions for one asset with the same KeyMaterial.
     * Each item has `playlist` (source path), `videoCodec` (`h264` or `hevc`),
     * and `shortEdgePixels` (integer).
     * The caller can assemble its master playlist from the returned playlist map.
     *
     * @param array<int,array{playlist:string,videoCodec:string,shortEdgePixels:int}> $renditions
     * @return array{playlists:array<string,array<int,string>>,objects:array<int,string>}
     */
    public function packageRenditions(array $renditions, string $outputRoot, string $versionId, KeyMaterial $keyMaterial): array
    {
        if ($renditions === []) throw new \InvalidArgumentException('At least one media rendition is required.');
        if ($versionId === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $versionId) || $versionId === '.' || $versionId === '..') throw new \InvalidArgumentException('versionId must be a safe single path component.');
        if (file_exists($outputRoot)) throw new \InvalidArgumentException('The package output root must not already exist.');
        $parent = realpath(dirname($outputRoot));
        if ($parent === false || !is_dir($parent)) throw new \InvalidArgumentException('The output parent directory must already exist.');

        // Preflight all rendition entries and composite keys before creating any
        // staging directory or reading any playlist/media file (zero-write guarantee).
        $validatedRenditions = self::preflightRenditions($renditions);

        $outputRoot = $parent . DIRECTORY_SEPARATOR . basename($outputRoot);
        $stage = $outputRoot . '.staging-' . bin2hex(random_bytes(8));
        $parts = $stage . '.parts';
        if (!mkdir($stage, 0700) || !mkdir($parts, 0700)) {
            self::removeDirectory($stage);
            throw new \RuntimeException('Unable to create a rendition package staging directory.');
        }
        $playlistPaths = [];
        $objectPaths = [];
        try {
            foreach ($validatedRenditions as $rendition) {
                $codec = $rendition['videoCodec'];
                $edge = $rendition['shortEdgePixels'];
                $partRoot = $parts . DIRECTORY_SEPARATOR . $codec . '-' . (string) $edge;
                mkdir($partRoot, 0700);
                $result = $this->package($rendition['playlist'], $partRoot . DIRECTORY_SEPARATOR . 'package', $versionId, $codec, $edge, $keyMaterial);
                $packageRoot = $partRoot . DIRECTORY_SEPARATOR . 'package';
                $this->mergeDirectory($packageRoot . DIRECTORY_SEPARATOR . 'media', $stage . DIRECTORY_SEPARATOR . 'media');
                $renditionRoot = $stage . DIRECTORY_SEPARATOR . 'renditions' . DIRECTORY_SEPARATOR . $codec . DIRECTORY_SEPARATOR . (string) $edge;
                $this->mergeDirectory($packageRoot, $renditionRoot, ['media']);
                $playlistPaths[$codec][$edge] = $outputRoot . DIRECTORY_SEPARATOR . 'renditions' . DIRECTORY_SEPARATOR . $codec . DIRECTORY_SEPARATOR . (string) $edge . DIRECTORY_SEPARATOR . basename($result['playlist']);
                foreach ($result['objects'] as $object) {
                    $objectPaths[] = $outputRoot . DIRECTORY_SEPARATOR . str_replace($packageRoot . DIRECTORY_SEPARATOR, '', $object);
                }
                self::removeDirectory($partRoot);
            }
            if (file_exists($outputRoot) || !rename($stage, $outputRoot)) throw new \RuntimeException('Unable to publish the immutable rendition package.');
            self::removeDirectory($parts);
            return ['playlists' => $playlistPaths, 'objects' => $objectPaths];
        } catch (\Throwable $error) {
            self::removeDirectory($stage);
            self::removeDirectory($parts);
            throw $error;
        }
    }

    /**
     * Package one completed local fMP4 VOD media playlist as a single encrypted
     * `stream.m4s` object addressed with `#EXT-X-MAP` + `#EXT-X-BYTERANGE`.
     *
     * @return array{playlist:string,objects:array<int,string>}
     */
    public function packageSingleFile(string $sourcePlaylist, string $outputRoot, string $versionId, string $videoCodec, int $shortEdgePixels, KeyMaterial $keyMaterial): array
    {
        if (PHP_INT_SIZE < 8) {
            throw new \RuntimeException('Single-file BYTERANGE packaging requires 64-bit PHP.');
        }
        if ($versionId === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $versionId) || $versionId === '.' || $versionId === '..') {
            throw new \InvalidArgumentException('versionId must be a safe single path component.');
        }
        InitVideoCodecValidator::assertSupportedCodec($videoCodec);
        if ($shortEdgePixels < 1 || $shortEdgePixels > 65535) {
            throw new \InvalidArgumentException('shortEdgePixels must be between 1 and 65535.');
        }
        if (file_exists($outputRoot)) {
            throw new \InvalidArgumentException('The package output root must not already exist.');
        }
        $parent = realpath(dirname($outputRoot));
        if ($parent === false || !is_dir($parent)) {
            throw new \InvalidArgumentException('The output parent directory must already exist.');
        }
        // Validate playlist, sources, and init segment BEFORE creating staging (B20).
        $plan = self::prepareSingleFilePlan($sourcePlaylist, $videoCodec);

        $finalOutputRoot = $parent . DIRECTORY_SEPARATOR . basename($outputRoot);
        $stage = $finalOutputRoot . '.staging-' . bin2hex(random_bytes(8));
        if (!mkdir($stage, 0700)) {
            throw new \RuntimeException('Unable to create a single-file staging package directory.');
        }
        try {
            $result = $this->writeSingleFilePlanIntoStage($plan, $stage, null, $versionId, $videoCodec, $shortEdgePixels, $keyMaterial);
            if (file_exists($finalOutputRoot) || !rename($stage, $finalOutputRoot)) {
                throw new \RuntimeException('Unable to publish the immutable single-file package output.');
            }
            return [
                'playlist' => str_replace($stage, $finalOutputRoot, $result['playlist']),
                'objects' => [str_replace($stage, $finalOutputRoot, $result['object'])],
            ];
        } catch (\Throwable $error) {
            self::removeDirectory($stage);
            throw $error;
        }
    }

    /**
     * Package multiple video renditions into single encrypted `stream.m4s` objects
     * directly inside one shared staging root (no mergeDirectory re-copy).
     *
     * @param array<int,array{playlist:string,videoCodec:string,shortEdgePixels:int}> $renditions
     * @return array{playlists:array<string,array<int,string>>,objects:array<int,string>}
     */
    public function packageSingleFileRenditions(array $renditions, string $outputRoot, string $versionId, KeyMaterial $keyMaterial): array
    {
        if (PHP_INT_SIZE < 8) {
            throw new \RuntimeException('Single-file BYTERANGE packaging requires 64-bit PHP.');
        }
        if ($renditions === []) {
            throw new \InvalidArgumentException('At least one media rendition is required.');
        }
        if ($versionId === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $versionId) || $versionId === '.' || $versionId === '..') {
            throw new \InvalidArgumentException('versionId must be a safe single path component.');
        }
        if (file_exists($outputRoot)) {
            throw new \InvalidArgumentException('The package output root must not already exist.');
        }
        $parent = realpath(dirname($outputRoot));
        if ($parent === false || !is_dir($parent)) {
            throw new \InvalidArgumentException('The output parent directory must already exist.');
        }

        // 1. Preflight all arguments and composite keys before any file reads (zero-write).
        $validatedRenditions = self::preflightRenditions($renditions);
        // 2. Parse & validate every source playlist and init BEFORE creating staging (B20).
        $plans = [];
        foreach ($validatedRenditions as $rendition) {
            $plans[] = [
                'rendition' => $rendition,
                'plan' => self::prepareSingleFilePlan($rendition['playlist'], $rendition['videoCodec']),
            ];
        }

        $finalOutputRoot = $parent . DIRECTORY_SEPARATOR . basename($outputRoot);
        $stage = $finalOutputRoot . '.staging-' . bin2hex(random_bytes(8));
        if (!mkdir($stage, 0700)) {
            throw new \RuntimeException('Unable to create a single-file rendition staging directory.');
        }
        $playlistPaths = [];
        $objectPaths = [];
        try {
            foreach ($plans as $entry) {
                $codec = $entry['rendition']['videoCodec'];
                $edge = $entry['rendition']['shortEdgePixels'];
                $playlistRelativeDir = 'renditions' . DIRECTORY_SEPARATOR . $codec . DIRECTORY_SEPARATOR . (string) $edge;
                $result = $this->writeSingleFilePlanIntoStage($entry['plan'], $stage, $playlistRelativeDir, $versionId, $codec, $edge, $keyMaterial);
                $playlistPaths[$codec][$edge] = str_replace($stage, $finalOutputRoot, $result['playlist']);
                $objectPaths[] = str_replace($stage, $finalOutputRoot, $result['object']);
            }
            if (file_exists($finalOutputRoot) || !rename($stage, $finalOutputRoot)) {
                throw new \RuntimeException('Unable to publish the immutable single-file rendition package.');
            }
            return ['playlists' => $playlistPaths, 'objects' => $objectPaths];
        } catch (\Throwable $error) {
            self::removeDirectory($stage);
            throw $error;
        }
    }

    /**
     * Validate all rendition entries and deduplicate `(videoCodec, shortEdgePixels)` keys.
     *
     * @param array<int,array<string,mixed>> $renditions
     * @return array<int,array{playlist:string,videoCodec:string,shortEdgePixels:int}>
     */
    private static function preflightRenditions(array $renditions): array
    {
        $seenKeys = [];
        $validated = [];
        foreach ($renditions as $rendition) {
            if (!isset($rendition['playlist'], $rendition['videoCodec'], $rendition['shortEdgePixels'])
                || !is_string($rendition['playlist'])
                || !is_string($rendition['videoCodec'])
                || !is_int($rendition['shortEdgePixels'])) {
                throw new \InvalidArgumentException('Each rendition requires a playlist path, videoCodec string, and integer shortEdgePixels.');
            }
            $codec = $rendition['videoCodec'];
            $edge = $rendition['shortEdgePixels'];
            InitVideoCodecValidator::assertSupportedCodec($codec);
            if ($edge < 1 || $edge > 65535) {
                throw new \InvalidArgumentException('shortEdgePixels must be between 1 and 65535.');
            }
            $compositeKey = $codec . '/' . $edge;
            if (isset($seenKeys[$compositeKey])) {
                throw new \InvalidArgumentException(sprintf('Duplicate rendition composite key "%s" (videoCodec=%s, shortEdgePixels=%d).', $compositeKey, $codec, $edge));
            }
            $seenKeys[$compositeKey] = true;
            $validated[] = ['playlist' => $rendition['playlist'], 'videoCodec' => $codec, 'shortEdgePixels' => $edge];
        }

        return $validated;
    }

    /**
     * Parse and validate a source VOD playlist, its EXT-X-MEDIA-SEQUENCE tag (B19),
     * all referenced local segment paths, and its init segment BEFORE staging (B20).
     *
     * @return array{resolvedPlaylist:string,sourceRoot:string,mediaSequence:int,hasVersion:bool,segments:array<int,string>,parsedLines:array<int,array<string,mixed>>,mapBytes:string}
     */
    private static function prepareSingleFilePlan(string $sourcePlaylist, string $videoCodec): array
    {
        $resolvedPlaylist = realpath($sourcePlaylist) ?: '';
        if ($resolvedPlaylist === '' || !is_file($resolvedPlaylist)) {
            throw new \InvalidArgumentException('The source media playlist must be an existing local file.');
        }
        $sourceRoot = dirname($resolvedPlaylist);
        $lines = file($resolvedPlaylist, FILE_IGNORE_NEW_LINES);
        if ($lines === false || $lines === [] || trim($lines[0]) !== '#EXTM3U') {
            throw new \UnexpectedValueException('Invalid HLS media playlist.');
        }

        $mediaSequence = null;
        $hasEndList = false;
        $hasExtInf = false;
        $hasVersion = false;
        $mapSource = null;
        $segments = [];
        $parsedLines = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (strpos($trimmed, '#EXT-X-BYTERANGE:') === 0) {
                throw new \InvalidArgumentException('Source playlists with existing EXT-X-BYTERANGE tags are not supported in single-file mode.');
            }
            if (preg_match('/^#EXT-X-VERSION:(\d+)$/', $trimmed, $matches)) {
                $hasVersion = true;
                $version = max(7, (int) $matches[1]);
                $parsedLines[] = ['kind' => 'line', 'value' => '#EXT-X-VERSION:' . $version];
                continue;
            }
            if (strpos($trimmed, '#EXT-X-MEDIA-SEQUENCE:') === 0) {
                // B19: distinguish absent from invalid, duplicate, or late EXT-X-MEDIA-SEQUENCE.
                if ($segments !== []) {
                    throw new \UnexpectedValueException('EXT-X-MEDIA-SEQUENCE must appear before the first media segment.');
                }
                if ($mediaSequence !== null) {
                    throw new \UnexpectedValueException('Duplicate EXT-X-MEDIA-SEQUENCE tag in source playlist.');
                }
                $rawSeq = substr($trimmed, strlen('#EXT-X-MEDIA-SEQUENCE:'));
                if ($rawSeq === '' || !preg_match('/^\d+$/', $rawSeq)) {
                    throw new \InvalidArgumentException(sprintf('Invalid EXT-X-MEDIA-SEQUENCE value "%s"; expected non-negative decimal integer.', $rawSeq));
                }
                $mediaSequence = (int) $rawSeq;
                $parsedLines[] = ['kind' => 'line', 'value' => $line];
                continue;
            }
            if ($trimmed === '#EXT-X-ENDLIST') {
                $hasEndList = true;
                $parsedLines[] = ['kind' => 'line', 'value' => $line];
                continue;
            }
            if (strpos($trimmed, '#EXTINF:') === 0) {
                $hasExtInf = true;
                $parsedLines[] = ['kind' => 'line', 'value' => $line];
                continue;
            }
            if (strpos($trimmed, '#EXT-X-MAP:') === 0) {
                if ($mapSource !== null) {
                    throw new \UnexpectedValueException('Single-file mode requires exactly one EXT-X-MAP tag.');
                }
                if ($segments !== []) {
                    throw new \UnexpectedValueException('EXT-X-MAP must appear before the first media segment.');
                }
                if (preg_match('/(?:^|,)\s*BYTERANGE=/i', substr($trimmed, strpos($trimmed, ':') + 1))) {
                    throw new \InvalidArgumentException('Source EXT-X-MAP with existing BYTERANGE is not supported in single-file mode.');
                }
                $mapUri = self::attribute($trimmed, 'URI');
                $mapSource = self::resolveLocal($sourceRoot, $mapUri);
                $parsedLines[] = ['kind' => 'map'];
                continue;
            }
            if ($trimmed !== '' && $trimmed[0] !== '#') {
                if (!$hasExtInf) {
                    throw new \UnexpectedValueException('Each media object URI must follow an EXTINF line.');
                }
                $segments[] = self::resolveLocal($sourceRoot, $trimmed);
                $parsedLines[] = ['kind' => 'segment', 'index' => count($segments) - 1];
                $hasExtInf = false;
                continue;
            }
            $parsedLines[] = ['kind' => 'line', 'value' => $line];
        }

        if (!$hasEndList || $hasExtInf || $segments === []) {
            throw new \UnexpectedValueException('Only complete non-empty VOD playlists ending in EXT-X-ENDLIST can be packaged.');
        }
        if ($mapSource === null) {
            throw new \UnexpectedValueException('Single-file mode requires an EXT-X-MAP initialization segment.');
        }

        $effectiveStart = $mediaSequence ?? 0;
        $lastSequence = $effectiveStart + count($segments) - 1;
        if ($effectiveStart < 0 || $lastSequence > self::SINGLE_FILE_MAX_MEDIA_SEQUENCE) {
            throw new \OutOfRangeException(sprintf(
                'Single-file media sequence range %d..%d exceeds the reserved init limit (%d).',
                $effectiveStart,
                $lastSequence,
                self::SINGLE_FILE_MAX_MEDIA_SEQUENCE
            ));
        }

        $mapBytes = file_get_contents($mapSource);
        if ($mapBytes === false) {
            throw new \RuntimeException('Unable to read the initialization segment.');
        }
        InitVideoCodecValidator::assertMatchesCodec($mapBytes, $videoCodec);

        return [
            'resolvedPlaylist' => $resolvedPlaylist,
            'sourceRoot' => $sourceRoot,
            'mediaSequence' => $effectiveStart,
            'hasVersion' => $hasVersion,
            'segments' => $segments,
            'parsedLines' => $parsedLines,
            'mapBytes' => $mapBytes,
        ];
    }

    /**
     * Stream-encrypt a pre-validated VOD plan directly into `$stageRoot` as a single `stream.m4s`.
     *
     * @param array{resolvedPlaylist:string,sourceRoot:string,mediaSequence:int,hasVersion:bool,segments:array<int,string>,parsedLines:array<int,array<string,mixed>>,mapBytes:string} $plan
     * @return array{playlist:string,object:string}
     */
    private function writeSingleFilePlanIntoStage(
        array $plan,
        string $stageRoot,
        ?string $playlistRelativeDir,
        string $versionId,
        string $videoCodec,
        int $shortEdgePixels,
        KeyMaterial $keyMaterial
    ): array {
        $resolvedPlaylist = $plan['resolvedPlaylist'];
        $sourceRoot = $plan['sourceRoot'];
        $mediaSequence = $plan['mediaSequence'];
        $hasVersion = $plan['hasVersion'];
        $segments = $plan['segments'];
        $parsedLines = $plan['parsedLines'];
        $mapBytes = $plan['mapBytes'];

        $assetHex = self::assetIdHex($keyMaterial->getAssetId());
        $relativeStream = 'media/' . $assetHex . '/' . $keyMaterial->getKeyId() . '/' . $versionId . '/' . $videoCodec . '/' . $shortEdgePixels . '/stream.m4s';
        $rootRelativeUri = '/' . $relativeStream;
        $targetStream = $stageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeStream);
        $targetDir = dirname($targetStream);
        if (!is_dir($targetDir) && !mkdir($targetDir, 0700, true) && !is_dir($targetDir)) {
            throw new \RuntimeException('Unable to create encrypted single-file object directory.');
        }

        $destination = @fopen($targetStream, 'xb');
        if ($destination === false) {
            throw new \RuntimeException('Refusing to overwrite an existing single-file package object.');
        }

        $offset = 0;
        $initRange = null;
        $segmentRanges = [];
        try {
            $initStream = fopen('php://temp', 'w+b');
            if ($initStream === false) {
                throw new \RuntimeException('Unable to open temporary stream for init encryption.');
            }
            try {
                if (fwrite($initStream, $mapBytes) !== strlen($mapBytes) || !rewind($initStream)) {
                    throw new \RuntimeException('Unable to stage the complete initialization segment.');
                }
                $this->encryptor->encryptStream($initStream, $destination, $keyMaterial, $shortEdgePixels, self::INIT_SEGMENT_SEQUENCE);
            } finally {
                fclose($initStream);
            }
            $afterInit = self::checkedFtell($destination);
            $initLength = $afterInit - $offset;
            if ($initLength <= 0) {
                throw new \RuntimeException('Encrypted init segment produced an invalid byte length.');
            }
            $initRange = $initLength . '@' . $offset;
            $offset = $afterInit;

            foreach ($segments as $index => $segmentPath) {
                $input = fopen($segmentPath, 'rb');
                if ($input === false) {
                    throw new \RuntimeException('Unable to open a source media segment.');
                }
                try {
                    $this->encryptor->encryptStream($input, $destination, $keyMaterial, $shortEdgePixels, $mediaSequence + $index);
                } finally {
                    fclose($input);
                }
                $afterSeg = self::checkedFtell($destination);
                $segLength = $afterSeg - $offset;
                if ($segLength <= 0) {
                    throw new \RuntimeException('Encrypted media segment produced an invalid byte length.');
                }
                $segmentRanges[$index] = $segLength . '@' . $offset;
                $offset = $afterSeg;
            }
        } catch (\Throwable $error) {
            fclose($destination);
            @unlink($targetStream);
            throw $error;
        }
        fclose($destination);

        clearstatcache(true, $targetStream);
        $physicalSize = filesize($targetStream);
        if ($physicalSize === false || $physicalSize !== $offset) {
            @unlink($targetStream);
            throw new \RuntimeException('Single-file object size does not match accumulated BYTERANGE end offset.');
        }

        $rewritten = [];
        foreach ($parsedLines as $idx => $entry) {
            if ($entry['kind'] === 'map') {
                $rewritten[] = '#EXT-X-MAP:URI="' . $rootRelativeUri . '",BYTERANGE="' . $initRange . '"';
            } elseif ($entry['kind'] === 'segment') {
                $rewritten[] = '#EXT-X-BYTERANGE:' . $segmentRanges[$entry['index']];
                $rewritten[] = $rootRelativeUri;
            } else {
                $rewritten[] = $entry['value'];
                if ($idx === 0 && !$hasVersion) {
                    $rewritten[] = '#EXT-X-VERSION:7';
                }
            }
        }

        $playlistPath = $playlistRelativeDir === null
            ? $stageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::relativeUri($sourceRoot, $resolvedPlaylist))
            : $stageRoot . DIRECTORY_SEPARATOR . $playlistRelativeDir . DIRECTORY_SEPARATOR . basename($resolvedPlaylist);
        self::writeExclusive($playlistPath, implode("\n", $rewritten) . "\n");

        return ['playlist' => $playlistPath, 'object' => $targetStream];
    }

    private static function checkedFtell($stream): int
    {
        $position = ftell($stream);
        if ($position === false) {
            throw new \RuntimeException('Unable to determine current byte offset in single-file stream.');
        }

        return $position;
    }

    /** Merge a package tree without overwriting any path; `$excluded` excludes top-level names. */
    private function mergeDirectory(string $source, string $destination, array $excluded = []): void
    {
        if (!is_dir($source)) return;
        if (!is_dir($destination) && !mkdir($destination, 0700, true) && !is_dir($destination)) throw new \RuntimeException('Unable to create merged rendition directory.');
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $excluded, true)) continue;
            $sourcePath = $source . DIRECTORY_SEPARATOR . $entry;
            $destinationPath = $destination . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($sourcePath)) {
                $this->mergeDirectory($sourcePath, $destinationPath);
            } else {
                $input = fopen($sourcePath, 'rb');
                if ($input === false) throw new \RuntimeException('Unable to open package artifact for merge.');
                $output = @fopen($destinationPath, 'xb');
                if ($output === false) { fclose($input); throw new \RuntimeException('Refusing to overwrite a merged package artifact.'); }
                $copied = stream_copy_to_stream($input, $output);
                fclose($input);
                fclose($output);
                if ($copied === false) { @unlink($destinationPath); throw new \RuntimeException('Unable to merge package artifact.'); }
            }
        }
    }

    private static function attribute(string $line, string $name): string
    {
        if (!preg_match('/(?:^|,)\s*' . preg_quote($name, '/') . '="([^"]+)"/', substr($line, strpos($line, ':') + 1), $matches)) throw new \UnexpectedValueException('EXT-X-MAP must contain a quoted URI.');
        return $matches[1];
    }

    private static function resolveLocal(string $root, string $uri): string
    {
        if ($uri === '' || strpos($uri, '?') !== false || strpos($uri, '#') !== false || preg_match('/^[a-z][a-z0-9+.-]*:/i', $uri) || strpos($uri, '\\') !== false) throw new \UnexpectedValueException('Only unsigned local playlist URIs are supported by the packager.');
        $path = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, rawurldecode($uri)));
        if ($path === false || !is_file($path) || strpos($path, $root . DIRECTORY_SEPARATOR) !== 0) throw new \UnexpectedValueException('A playlist resource is missing or escapes its source directory.');
        return $path;
    }

    private static function relativeUri(string $root, string $path): string
    {
        return str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($root) + 1));
    }

    private static function copyExclusive(string $source, string $target): void
    {
        $bytes = file_get_contents($source);
        if ($bytes === false) throw new \RuntimeException('Unable to read the initialization segment.');
        self::writeExclusive($target, $bytes);
    }

    private static function writeExclusive(string $path, string $bytes): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new \RuntimeException('Unable to create package directory.');
        $stream = @fopen($path, 'xb');
        if ($stream === false) throw new \RuntimeException('Refusing to overwrite an existing package object.');
        try {
            $written = 0;
            while ($written < strlen($bytes)) {
                $count = fwrite($stream, substr($bytes, $written));
                if ($count === false || $count === 0) throw new \RuntimeException('Unable to write package output.');
                $written += $count;
            }
        } catch (\Throwable $error) {
            fclose($stream);
            @unlink($path);
            throw $error;
        }
        fclose($stream);
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) return;
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) self::removeDirectory($path); else @unlink($path);
        }
        @rmdir($directory);
    }

    private static function assetIdHex(string $assetId): string
    {
        return bin2hex(Encryptor::uint64be($assetId));
    }
}
