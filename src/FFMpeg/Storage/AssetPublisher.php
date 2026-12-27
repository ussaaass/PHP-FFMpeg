<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Publishes only fully verified immutable versions. The transport owns cross-host conditions and retention. */
final class AssetPublisher
{
    public const MAX_POINTER_BYTES = 8192;
    private MultipartUploader $uploader;

    public function __construct(private ConditionalObjectStorage $storage, private string $bucket, ?UploadOptions $options = null)
    {
        if (!$storage->supportsPublication()) throw new UploadException('unsupported_publication', 'publish');
        $this->uploader = new MultipartUploader($storage, $options);
    }

    /** @internal */
    public static function prefix(string $asset, string $version): string
    {
        return 'assets/'.$asset.'/versions/'.$version.'/';
    }

    /** Re-run with the same checkpoint and authenticated local inventory after interruption. */
    public function publish(AssetManifest $manifest, PublicationCheckpoint $checkpoint, ?TransferControl $control = null): array
    {
        $inventory = $manifest->body();
        AssetManifest::validate($inventory, false);
        $binding = hash('sha256', self::json([$this->storage->identity(), $this->bucket, $inventory]));
        return $checkpoint->locked(function (?array $state) use ($manifest, $checkpoint, $inventory, $binding, $control): array {
            $asset = $inventory['asset'];
            $version = $inventory['version'];
            $state = $this->begin($asset, $version, $binding, $state, $checkpoint, $control);
            if ($state['status'] !== 'building') return $this->reconcile($state, $checkpoint, $control);

            $prefix = self::prefix($asset, $version);
            $entries = $inventory['files'];
            $count = count($entries);
            $planned = array_sum(array_column($entries, 'bytes'));
            $verified = $index = $reused = 0;
            $metrics = [];
            foreach ($entries as $path => $entry) {
                $control?->guard('asset_upload');
                $file = $manifest->directory().'/'.$path;
                if (realpath($file) !== $file) throw new UploadException('invalid_asset_path', 'asset_upload');
                $child = $checkpoint->child($binding, $path);
                $before = $child->status()->state();
                $target = $this->target($prefix.$path);
                $result = $this->upload($file, $target, $child, $entry['sha256'], $before, $control?->forObject());
                $inventory['files'][$path]['receipt'] = VerifiedRead::encode($result->receipt());
                foreach ($result->metrics() as $name => $value) {
                    $metrics[$name] = $name === 'spoolPeakBytes' ? max($metrics[$name] ?? 0, $value) : ($metrics[$name] ?? 0) + $value;
                }
                if ($before === 'verified') $reused += $entry['bytes'];
                $verified += $entry['bytes'];
                $control?->report($metrics + ['scope' => 'asset', 'stage' => 'asset_upload', 'object' => $path,
                    'objectIndex' => ++$index, 'objectCount' => $count, 'plannedBytes' => $planned,
                    'verifiedBytes' => $verified, 'verifiedObjects' => $index, 'reusedObjectBytes' => $reused,
                    'percent' => min(95, 95 * $verified / $planned)]);
            }
            $control?->guard('asset_upload');
            $control?->guard('manifest');
            $text = self::json($inventory);
            if (strlen($text) > AssetManifest::MAX_BYTES) throw new UploadException('budget', 'manifest');
            $control?->guard('manifest');
            $file = tmpfile();
            if ($file === false) throw new UploadException('spool_failure', 'manifest');
            try {
                if (fwrite($file, $text) !== strlen($text) || !fflush($file)) throw new UploadException('spool_failure', 'manifest');
                $child = $checkpoint->child($binding, 'manifest.json');
                $filePath = stream_get_meta_data($file)['uri'];
                $digest = hash('sha256', $text);
                $result = $this->upload($filePath, $this->target($prefix.'manifest.json'), $child, $digest, $child->status()->state(), $control?->forObject());
            } finally {
                fclose($file);
            }
            $control?->guard('manifest');
            $ref = ['sha256' => $digest, 'receipt' => VerifiedRead::encode($result->receipt())];
            $state = $this->prepare($state, $ref, $checkpoint, $control);
            return $this->reconcile($state, $checkpoint, $control) + ['metrics' => $metrics + ['reusedObjectBytes' => $reused]];
        });
    }

    /** Restore a previously opened version through another conditional commit with a fresh identity. */
    public function rollback(VersionSession $session, PublicationCheckpoint $checkpoint, ?TransferControl $control = null): array
    {
        $asset = $session->asset();
        $version = $session->version();
        $ref = $session->reference();
        $binding = hash('sha256', self::json([$this->storage->identity(), $this->bucket, $asset, $version, $ref, 'rollback']));
        return $checkpoint->locked(function (?array $state) use ($asset, $version, $ref, $binding, $checkpoint, $control): array {
            if ($state === null || ($state['schema'] === 'f25-publication/2' && $state['status'] === 'building')) {
                $candidate = $this->loadVersion($asset, $version, $ref, $control, true);
            }
            $state = $this->begin($asset, $version, $binding, $state, $checkpoint, $control);
            if ($state['status'] === 'building') {
                $candidate->assertCurrentObjects($control, true);
                $state = $this->prepare($state, $ref, $checkpoint, $control);
            }
            return $this->reconcile($state, $checkpoint, $control);
        });
    }

    public function open(string $asset, ?TransferControl $control = null): VersionSession
    {
        $current = $this->current($asset, $control);
        if ($current === null) throw new UploadException('unpublished_asset', 'read');
        return $this->loadVersion($asset, $current['value']['version'], $current['value']['manifest'], $control);
    }

    /** Read-only diagnosis for pre-coverage intents. A different current cannot prove a negative. */
    public function inspectLegacy(PublicationCheckpoint $checkpoint): array
    {
        return $checkpoint->locked(function (?array $state): array {
            if (($state['schema'] ?? null) !== 'f25-publication/1') throw new UploadException('not_legacy', 'publish');
            return $this->legacyResult($state);
        });
    }

    private function legacyResult(array $state): array
    {
        $observed = 'not_submitted';
        if (in_array($state['status'], ['attempted', 'published'], true)) {
            $observed = 'publication_unknown';
            try {
                $current = $this->current($state['asset'], null);
                if ($current !== null && $current['value'] === $state['pointer']) $observed = 'current';
                elseif ($current !== null && $state['status'] === 'published') $observed = 'superseded';
            } catch (UploadException $error) {
                // An unavailable or inconsistent current cannot settle the historical intent.
            }
        } elseif ($state['status'] === 'conflict') {
            $observed = 'conflict';
        }
        return ['status' => $observed, 'intent' => $state['status'], 'asset' => $state['asset'],
            'version' => $state['version'], 'reason' => 'media_coverage_required', 'percent' => null];
    }

    private function upload(string $file, ObjectTarget $target, UploadCheckpoint $child, string $digest,
        string $phase, ?TransferControl $control): UploadResult
    {
        $result = $phase === 'new' ? $this->uploader->upload($file, $target, $child, $digest, $control)
            : $this->uploader->resume($file, $target, $child, $digest, $control);
        if ($result->receipt() === null) throw new UploadException($result->status()->state(), 'asset_upload');
        return $result;
    }

    private function begin(string $asset, string $version, string $binding, ?array $state,
        PublicationCheckpoint $checkpoint, ?TransferControl $control): array
    {
        if ($state !== null) {
            if ($state['schema'] === 'f25-publication/1') {
                $diagnosis = $this->legacyResult($state);
                throw new UploadException('media_coverage_required', 'publish', false, $diagnosis);
            }
            if ($state['binding'] !== $binding) throw new UploadException('identity_conflict', 'publish');
            if ($state['status'] !== 'attempted') $control?->guard('publish');
            return $state;
        }
        $control?->guard('publish');
        $current = $this->current($asset, $control);
        if ($current !== null) {
            $this->loadVersion($asset, $current['value']['version'], $current['value']['manifest'], $control);
        }
        $state = ['schema' => 'f25-publication/2', 'status' => 'building', 'binding' => $binding,
            'asset' => $asset, 'version' => $version, 'expected' => $current['receipt'] ?? null,
            'revision' => ($current['value']['revision'] ?? 0) + 1, 'commit' => bin2hex(random_bytes(32)),
            'pointer' => null];
        if (!is_int($state['revision'])) throw new UploadException('revision_limit', 'publish');
        $checkpoint->save($state);
        $control?->guard('publish_prepare');
        return $state;
    }

    private function prepare(array $state, array $ref, PublicationCheckpoint $checkpoint, ?TransferControl $control): array
    {
        $control?->guard('publish_prepare');
        $state['pointer'] = ['schema' => 'f25-current/1', 'asset' => $state['asset'], 'version' => $state['version'],
            'revision' => $state['revision'], 'commit' => $state['commit'], 'manifest' => $ref];
        $state['pointer']['checksum'] = hash('sha256', self::json($state['pointer']));
        $state['status'] = 'prepared';
        $checkpoint->save($state);
        $control?->guard('publish_prepare');
        return $state;
    }

    private function reconcile(array $state, PublicationCheckpoint $checkpoint, ?TransferControl $control): array
    {
        if ($state['status'] === 'conflict') return $this->result($state, 'conflict', $control);
        $asset = $state['asset'];
        $pending = $state['status'] === 'attempted';
        // Once issued, even a cancelled caller must reconcile the remote observation before returning.
        if ($pending) {
            try {
                $current = $this->current($asset, null);
            } catch (UploadException $error) {
                return $this->result($state, 'publication_unknown', $control, 'publish_commit');
            }
        } else {
            $current = $this->current($asset, $control);
        }
        if (($current['value'] ?? null) === $state['pointer']) {
            $state['status'] = 'published';
            $checkpoint->save($state);
            return $this->result($state, 'published', $control, $pending ? 'publish_commit' : 'publish');
        }
        if ($state['status'] === 'published') return $this->result($state, 'superseded', $control);
        if (($current['receipt'] ?? null) !== $state['expected']) {
            if ($pending) return $this->result($state, 'publication_unknown', $control, 'publish_commit');
            $state['status'] = 'conflict';
            $checkpoint->save($state);
            return $this->result($state, 'conflict', $control);
        }
        $ref = $state['pointer']['manifest'];
        $this->loadVersion($asset, $state['version'], $ref, $control, true)->assertCurrentObjects($control);
        $control?->guard('publish');
        $control?->guard('publish_commit');
        $state['status'] = 'attempted';
        $checkpoint->save($state);
        $control?->checkTime('publish');
        $control?->guard('publish_commit');
        $rejected = false;
        try {
            $this->storage->putPointer($this->target('assets/'.$asset.'/current.json'), self::json($state['pointer']),
                $state['commit'], $state['expected'] === null ? null : VerifiedRead::receipt($state['expected']));
        } catch (UploadException $error) {
            $rejected = $error->reason() === 'conflict';
        }
        try {
            $current = $this->current($asset, null);
        } catch (UploadException $error) {
            return $this->result($state, 'publication_unknown', $control, 'publish_commit');
        }
        if (($current['value'] ?? null) === $state['pointer']) {
            $state['status'] = 'published';
        } elseif (!$pending && $rejected) {
            $state['status'] = 'conflict';
        } else {
            return $this->result($state, 'publication_unknown', $control, 'publish_commit');
        }
        $checkpoint->save($state);
        return $this->result($state, $state['status'], $control, 'publish_commit');
    }

    private function result(array $state, string $status, ?TransferControl $control, string $stage = 'publish'): array
    {
        $result = ['status' => $status, 'asset' => $state['asset'], 'version' => $state['version'],
            'revision' => $state['revision'], 'commit' => $state['commit'], 'percent' => $status === 'published' ? 100 : null];
        try {
            $control?->checkTime($stage);
            $control?->checkTime('publish');
        } catch (UploadException $error) {
            $result['percent'] = null;
            $result['controlOutcome'] = $error->reason();
        }
        $control?->report($result + ['scope' => 'asset', 'stage' => 'publish']);
        try {
            $control?->checkTime($stage);
            $control?->checkTime('publish');
        } catch (UploadException $error) {
            $result['percent'] = null;
            $result['controlOutcome'] = $error->reason();
        }
        return $result;
    }

    private function current(string $asset, ?TransferControl $control): ?array
    {
        if (!AssetManifest::validId($asset)) throw new \InvalidArgumentException('Invalid asset ID.');
        $control?->guard('current');
        $target = $this->target('assets/'.$asset.'/current.json');
        $receipt = $this->storage->head($target);
        $control?->guard('current');
        if ($receipt === null) return null;
        $value = VerifiedRead::json(VerifiedRead::text($this->storage, $target, $receipt, self::MAX_POINTER_BYTES, null, $control));
        if (array_keys($value) !== ['schema', 'asset', 'version', 'revision', 'commit', 'manifest', 'checksum']
            || $value['schema'] !== 'f25-current/1' || $value['asset'] !== $asset || !is_string($value['version'])
            || !AssetManifest::validId($value['version']) || !is_int($value['revision']) || $value['revision'] < 1
            || !VerifiedRead::digest($value['commit']) || $value['commit'] !== $receipt->marker()
            || !is_array($value['manifest']) || !VerifiedRead::digest($value['checksum'])
            || $value['checksum'] !== hash('sha256', self::json(array_slice($value, 0, -1, true)))) throw new UploadException('invalid_pointer', 'publish');
        $this->manifestReceipt($value['manifest']);
        $control?->guard('current');
        $actual = $this->storage->head($target);
        $control?->guard('current');
        if (!$receipt->matches($actual)) throw new UploadException('current_changed', 'publish', true);
        return ['receipt' => VerifiedRead::encode($receipt), 'value' => $value];
    }

    private function manifestReceipt(array $ref): ObjectReceipt
    {
        if (!VerifiedRead::digest($ref['sha256'] ?? null) || !is_array($ref['receipt'] ?? null)) {
            throw new UploadException('invalid_manifest', 'read');
        }
        return VerifiedRead::receipt($ref['receipt']);
    }

    private function loadVersion(string $asset, string $version, array $ref, ?TransferControl $control, bool $requireCoverage = false): VersionSession
    {
        $control?->guard('asset_verify');
        $target = $this->target(self::prefix($asset, $version).'manifest.json');
        $receipt = $this->manifestReceipt($ref);
        $body = VerifiedRead::json(VerifiedRead::text($this->storage, $target, $receipt, AssetManifest::MAX_BYTES, $ref['sha256'], $control));
        if (($body['asset'] ?? null) !== $asset
            || ($body['version'] ?? null) !== $version || ($body['entry'] ?? null) !== 'master.m3u8'
            || !VerifiedRead::digest($body['source'] ?? null)
            || !is_array($body['files'] ?? null) || count($body['files']) > AssetManifest::MAX_OBJECTS) {
            throw new UploadException('invalid_manifest', 'read');
        }
        if (!is_array($body['timingUs'] ?? null)) throw new UploadException('invalid_manifest', 'read');
        if (($body['schema'] ?? null) === 'f25-asset/1' && ($body['validation'] ?? null) === 'f24/1') {
            if ($requireCoverage) throw new UploadException('media_coverage_required', 'publish');
            self::validateFiles($body['files'], $body['timingUs']);
        } else {
            AssetManifest::validate($body, true);
        }
        $control?->guard('asset_verify');
        $actual = $this->storage->head($target);
        $control?->guard('asset_verify');
        if (!$receipt->matches($actual)) throw new UploadException('conflict', 'asset_verify');
        return new VersionSession($this->storage, $this->bucket, $body, $ref);
    }

    /** @internal */
    public static function validateFiles(array $files, array $timing, bool $remote = true): void
    {
        $bad = static function (): void { throw new UploadException('invalid_manifest', 'read'); };
        $variants = $files['master.m3u8']['refs'] ?? null;
        if (!is_array($variants) || !$variants || count($variants) > AssetManifest::MAX_RENDITIONS
            || $variants !== array_keys($timing)) $bad();
        $paths = ['master.m3u8' => 'playlist'];
        foreach ($variants as $variant) {
            if (!is_string($variant) || !preg_match('~\Av([A-Za-z0-9][A-Za-z0-9_-]{0,63})/index\.m3u8\z~', $variant, $match)) $bad();
            $paths[$variant] = 'playlist';
            $dir = dirname($variant).'/';
            $init = $dir.'init_'.$match[1].'.mp4';
            $paths[$init] = 'init';
            $refs = [$init];
            $times = $timing[$variant];
            if (!is_array($times) || !$times || array_keys($times) !== range(0, count($times) - 1)
                || count($paths) + count($times) > count($files)) $bad();
            $number = 0;
            foreach ($times as $time) {
                if (!is_int($time) || $time <= 0 || $time > 2100000) $bad();
                $segment = $dir.sprintf('segment_%05d.m4s', $number++);
                $paths[$segment] = 'segment';
                $refs[] = $segment;
            }
            if ($refs !== ($files[$variant]['refs'] ?? null)) $bad();
        }
        if (count($paths) !== count($files)) $bad();
        $total = 0;
        foreach ($paths as $path => $type) {
            $entry = $files[$path] ?? [];
            $fields = ['bytes', 'sha256', 'type', 'refs', 'mime'];
            if ($remote) $fields[] = 'receipt';
            if (!is_array($entry) || array_keys($entry) !== $fields || $entry['type'] !== $type || !VerifiedRead::digest($entry['sha256'])
                || ($entry['mime'] ?? null) !== AssetManifest::mime($type)
                || ($type !== 'playlist' && ($entry['refs'] ?? null) !== [])
                || !is_int($entry['bytes'] ?? null)
                || $entry['bytes'] < 1 || $entry['bytes'] > AssetManifest::MAX_OBJECT_BYTES
                || ($remote && (!is_array($entry['receipt']) || VerifiedRead::receipt($entry['receipt'])->bytes() !== $entry['bytes']))) $bad();
            $total += $entry['bytes'];
            if ($total > AssetManifest::MAX_MEDIA_BYTES) $bad();
        }
    }

    private function target(string $key): ObjectTarget { return new ObjectTarget($this->bucket, $key); }
    private static function json(array $value): string { return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
}
