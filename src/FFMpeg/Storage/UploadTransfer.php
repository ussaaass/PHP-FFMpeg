<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** @internal One locked invocation. */
final class UploadTransfer
{
    private array $metrics = ['requests' => 0, 'submittedBytes' => 0, 'retransmittedBytes' => 0,
        'reusedParts' => 0, 'reusedBytes' => 0, 'readbackBytes' => 0, 'checkpointWrites' => 0,
        'spoolPeakBytes' => 0, 'sourceHashSeconds' => 0.0, 'verifySeconds' => 0.0];

    public function __construct(private ObjectStorage $storage, private UploadOptions $options,
        private ObjectTarget $target, private UploadCheckpoint $checkpoint, private ?TransferControl $control = null)
    {
    }

    public function run(UploadSource $source, ?array $state, ?string $expectedSha256): UploadResult
    {
        $this->control?->guard('source');
        $begin = hrtime(true);
        $plan = $this->options->plan($source->bytes());
        if ($state === null && $plan['mode'] === 'multipart') {
            $this->requireMultipart();
        }
        [$digest, $digests] = $this->scan($source, $plan);
        if ($expectedSha256 !== null && $digest !== $expectedSha256) {
            throw new UploadException('source_digest_mismatch', 'source');
        }
        $identity = $this->storage->identity();
        if ($identity === '' || strlen($identity) > 2048) {
            throw new UploadException('invalid_storage_identity', 'identity');
        }
        $binding = hash('sha256', json_encode([$identity, $this->target->bucket(), $this->target->key(), $plan, $digest], JSON_THROW_ON_ERROR));
        if ($state === null) {
            $state = ['schema' => 'f25/2', 'binding' => $binding, 'run' => bin2hex(random_bytes(32)),
                'attempt' => 1, 'revision' => 0, 'state' => 'ready', 'source' => $digest, 'plan' => $plan,
                'upload' => null, 'parts' => [], 'object' => null, 'evidence' => null];
            $this->save($state);
        } else {
            if ($state['binding'] !== $binding || $state['source'] !== $digest || $state['plan'] !== $plan) {
                throw new UploadException('identity_conflict', 'identity');
            }
            foreach ($state['parts'] as $number => $part) {
                if ($part[1] !== $digests[$number]) {
                    throw new UploadException('invalid_checkpoint', 'checkpoint');
                }
            }
            if (in_array($state['state'], ['aborting', 'aborted'], true)) {
                throw new UploadException('abort_protected', 'checkpoint');
            }
            if ($state['state'] === 'conflict') {
                $this->control?->guard('request');
                $this->metrics['elapsedSeconds'] = (hrtime(true) - $begin) / 1e9;
                return new UploadResult(UploadCheckpoint::snapshot($state), $this->metrics);
            }
            if ($plan['mode'] === 'multipart' && in_array($state['state'], ['ready', 'uploading'], true)) {
                $this->requireMultipart();
            }
            if ($state['attempt'] >= 1000) {
                throw new UploadException('attempt_limit', 'checkpoint');
            }
            if ($state['schema'] === 'f25/1') {
                if ($state['state'] === 'verifying') {
                    throw new UploadException('legacy_snapshot_unknown', 'checkpoint');
                }
                $state['schema'] = 'f25/2';
                $state['evidence'] = null;
            }
            ++$state['attempt'];
            $this->save($state);
        }

        try {
            $this->transfer($state, $source, $digests);
        } catch (UploadException $error) {
            if ($error->reason() !== 'conflict') {
                $this->metrics['elapsedSeconds'] = (hrtime(true) - $begin) / 1e9;
                throw $error->withMetrics($this->metrics);
            }
            $state['object'] = null;
            $state['evidence'] = null;
            $this->save($state, 'conflict');
        }
        $this->metrics['elapsedSeconds'] = (hrtime(true) - $begin) / 1e9;
        $object = $state['object'];
        $receipt = $object === null ? null : new ObjectReceipt($object['bytes'], $object['etag'], $object['version'], $state['run']);
        $completionStage = $receipt === null ? 'request' : 'verify';
        $this->control?->guard($completionStage);
        $this->report($state, $receipt !== null);
        $this->control?->checkTime($completionStage);
        return new UploadResult(UploadCheckpoint::snapshot($state), $this->metrics, $receipt);
    }

    private function transfer(array &$state, UploadSource $source, array $digests): void
    {
        $phase = $state['state'];
        if ($phase === 'initiating') {
            // No safe way to discover which remotely created upload, if any, belongs to this run.
            return;
        }
        $recovering = in_array($phase, ['completing', 'completion_unknown', 'verifying', 'verified'], true);
        if ($recovering) {
            if ($this->verifyIfPresent($state)) {
                return;
            }
            if ($phase === 'verified') {
                throw new UploadException('conflict', 'verify');
            }
            if ($phase === 'verifying') {
                return; // A successful response was recorded; never issue the write again.
            }
        } elseif ($this->retry(fn () => $this->storage->head($this->target)) !== null) {
            throw new UploadException('conflict', 'destination');
        }

        if ($state['plan']['mode'] === 'put') {
            $body = $this->body($source, 0, $state['plan']['bytes'], $state['source']);
            try {
                $this->checkSource($source, $state);
                $this->commit($state, function () use ($state, $body, $phase): ?CommitReceipt {
                    $bytes = $state['plan']['bytes'];
                    $this->submitted($bytes, $phase !== 'ready');
                    if ($this->storage instanceof ObjectStorageCommitReceipts) {
                        return $this->storage->putWithReceipt($this->target, $body, $bytes, $state['source'], $state['run']);
                    }
                    $this->storage->put($this->target, $body, $bytes, $state['source'], $state['run']);
                    return null;
                });
            } finally {
                fclose($body);
            }
            return;
        }

        $this->requireMultipart();
        if ($phase === 'ready') {
            $this->control?->guard('initiate');
            $this->control?->guard('request');
            $this->save($state, 'initiating');
            try {
                $this->control?->checkTime('initiate');
                $this->control?->checkTime('request');
            } catch (UploadException $error) {
                $this->save($state, 'ready');
                throw $error;
            }
            try {
                $id = $this->request(fn () => $this->storage->initiate($this->target, $state['run']), false);
            } catch (UploadException $error) {
                $this->control?->guard('initiate');
                $this->control?->guard('request');
                if ($error->retryable() || $error->reason() === 'invalid_response') {
                    return;
                }
                throw $error;
            }
            if (!UploadCheckpoint::validUploadId($id)) {
                return;
            }
            $state['upload'] = $id;
            $this->save($state, 'uploading');
            $this->control?->guard('initiate');
            $this->control?->guard('request');
        }

        try {
            $remote = $this->list($state);
        } catch (UploadException $error) {
            if ($error->reason() !== 'missing_upload' || $state['state'] === 'uploading') {
                throw $error;
            }
            // The session may have disappeared between HEAD and ListParts because it completed.
            $this->verifyIfPresent($state);
            return;
        }
        if ($state['state'] === 'uploading') {
            $this->parts($state, $source, $digests, $remote);
        } else {
            // Resume an intent only with the exact ordered list previously committed to disk.
            $this->checkParts($state, $remote);
        }
        $this->checkSource($source, $state);
        $parts = [];
        for ($number = 1; $number <= $state['plan']['count']; ++$number) {
            [$bytes, $sha, $etag] = $state['parts'][$number];
            $parts[] = new StoredPart($number, $bytes, $etag, $sha);
        }
        $this->commit($state, function () use ($state, $parts): ?CommitReceipt {
            if ($this->storage instanceof ObjectStorageCommitReceipts) {
                return $this->storage->completeWithReceipt($this->target, $state['upload'], $parts);
            }
            $this->storage->complete($this->target, $state['upload'], $parts);
            return null;
        });
    }

    private function parts(array &$state, UploadSource $source, array $digests, array $remote): void
    {
        $plan = $state['plan'];
        $old = $state['parts'];
        $confirmed = [];
        foreach ($remote as $number => $part) {
            if ($part->bytes() === UploadSource::partLength($plan, $number) && $part->sha256() === $digests[$number]) {
                $confirmed[$number] = [$part->bytes(), $digests[$number], $part->etag()];
                ++$this->metrics['reusedParts'];
                $this->metrics['reusedBytes'] += $part->bytes();
            }
        }
        if ($confirmed !== $old) {
            $state['parts'] = $confirmed;
            $this->save($state);
        }
        foreach ($digests as $number => $sha) {
            if (isset($confirmed[$number])) {
                continue;
            }
            $bytes = UploadSource::partLength($plan, $number);
            $body = $this->body($source, ($number - 1) * $plan['partBytes'], $bytes, $sha);
            try {
                $retransmit = isset($remote[$number]) || isset($old[$number]);
                $etag = $this->retry(function () use ($state, $number, $body, $bytes, $sha, &$retransmit): string {
                    if (!rewind($body)) {
                        throw new UploadException('spool_io', 'part');
                    }
                    $this->submitted($bytes, $retransmit);
                    $retransmit = true;
                    return $this->storage->uploadPart($this->target, $state['upload'], $number, $body, $bytes, $sha);
                }, false);
            } finally {
                fclose($body);
            }
            if (!StoredPart::validTag($etag)) {
                throw new UploadException('invalid_response', 'part');
            }
            $state['parts'][$number] = [$bytes, $sha, $etag];
            $this->save($state);
            $this->control?->guard('request');
        }
        $this->checkParts($state, $this->list($state));
    }

    private function requireMultipart(): void
    {
        if ($this->storage instanceof MultipartStorageCapabilities && !$this->storage->supportsMultipart()) {
            throw (new UploadException('unsupported_multipart', 'configuration'))->withMetrics($this->metrics);
        }
    }

    private function list(array $state): array
    {
        $after = null;
        $parts = [];
        do {
            $page = $this->retry(fn () => $this->storage->listParts($this->target, $state['upload'], $after));
            $max = $after ?? 0;
            foreach ($page->parts() as $part) {
                if (!$part instanceof StoredPart || $part->number() <= ($after ?? 0) || isset($parts[$part->number()])
                    || $part->number() > $state['plan']['count']) {
                    throw new UploadException('invalid_part_list', 'list');
                }
                $parts[$part->number()] = $part;
                $max = max($max, $part->number());
            }
            $next = $page->next();
            if ($next !== null && ($max <= ($after ?? 0) || $next !== $max || $next >= $state['plan']['count'])) {
                throw new UploadException('invalid_part_list', 'pagination');
            }
            $after = $next;
        } while ($after !== null);
        ksort($parts, SORT_NUMERIC);
        return $parts;
    }

    private function checkParts(array $state, array $actual): void
    {
        if (count($actual) !== $state['plan']['count']) {
            throw new UploadException('part_mismatch', 'complete');
        }
        foreach ($actual as $number => $part) {
            if ($state['parts'][$number] !== [$part->bytes(), $part->sha256(), $part->etag()]) {
                throw new UploadException('part_mismatch', 'complete');
            }
        }
    }

    private function commit(array &$state, \Closure $write): void
    {
        $this->control?->guard('commit');
        $this->control?->guard('request');
        $this->save($state, 'completing');
        $this->control?->checkTime('commit');
        $this->control?->checkTime('request');
        try {
            $committed = $this->request($write, false);
        } catch (UploadException $error) {
            if ($error->reason() === 'invalid_commit_identity') {
                throw new UploadException('conflict', 'commit');
            }
            if ($error->reason() === 'conflict') {
                // A competing task may have won, or a previous request from this task completed.
                $this->save($state, 'verifying');
                $this->control?->guard('commit');
                $this->control?->guard('request');
                $this->verifyIfPresent($state);
            } else {
                $this->save($state, 'completion_unknown');
                $this->control?->guard('commit');
                $this->control?->guard('request');
                if (!$error->retryable() && !in_array($error->reason(), ['missing_upload', 'invalid_response'], true)) {
                    throw $error;
                }
            }
            return;
        }
        if ($committed !== null) {
            $state['evidence'] = ['etag' => $committed->etag(), 'version' => $committed->version()];
        }
        $this->save($state, 'verifying');
        $this->control?->guard('commit');
        $this->control?->guard('request');
        $this->verifyIfPresent($state);
    }

    private function verifyIfPresent(array &$state): bool
    {
        // A successful observation can close the write path. Validate and persist it
        // before reporting interruption, outside the request's retry loop.
        $receipt = $this->retry(fn () => $this->storage->head($this->target), checkAfter: false, stage: 'verify');
        if ($receipt === null) {
            $this->guardAfterVerificationRequest();
            return false;
        }
        $this->verify($state, $receipt);
        return true;
    }

    private function guardAfterVerificationRequest(): void
    {
        $this->control?->guard('request');
        $this->control?->guard('verify');
    }

    private function verify(array &$state, ObjectReceipt $head): void
    {
        $begin = hrtime(true);
        $bytes = $state['plan']['bytes'];
        $previous = $state['object'];
        $evidence = $state['evidence'];
        if ($head->marker() !== $state['run'] || $head->bytes() !== $bytes
            || ($previous !== null && !$head->matches(new ObjectReceipt($previous['bytes'], $previous['etag'],
                $previous['version'], $state['run'])))) {
            throw new UploadException('conflict', 'verify');
        }
        if (isset($evidence['bytes'])) {
            $expected = new ObjectReceipt($evidence['bytes'], $evidence['etag'], $evidence['version'], $evidence['marker']);
            if (!$expected->matches($head)) {
                throw new UploadException('conflict', 'verify');
            }
            $head = $expected;
        } elseif ($previous === null) {
            if ($evidence !== null && ($evidence['etag'] !== $head->etag()
                || ($evidence['version'] !== null && $evidence['version'] !== $head->version()))) {
                throw new UploadException('conflict', 'verify');
            }
            $state['evidence'] = ['bytes' => $bytes, 'etag' => $head->etag(), 'version' => $head->version(), 'marker' => $head->marker()];
            $this->save($state, 'verifying');
        }
        $this->guardAfterVerificationRequest();
        $digest = $state['source'];
        $this->retry(function () use ($head, $digest, $bytes): void {
            $hash = hash_init('sha256');
            $seen = 0;
            $read = $this->storage->read($this->target, $head, function (string $chunk) use ($hash, $bytes, &$seen): void {
                $this->control?->guard('verify');
                $seen += strlen($chunk);
                $this->metrics['readbackBytes'] += strlen($chunk);
                if ($seen > $bytes) {
                    throw new UploadException('invalid_response', 'verify');
                }
                hash_update($hash, $chunk);
            });
            if (!$head->matches($read)) {
                throw new UploadException('conflict', 'verify');
            }
            if ($seen < $bytes) {
                throw new UploadException('short_read', 'verify', true);
            }
            if (hash_final($hash) !== $digest) {
                throw new UploadException('conflict', 'verify');
            }
        }, stage: 'verify');
        // With versioned GET the previous version may still be readable after replacement.
        if (!$head->matches($this->retry(fn () => $this->storage->head($this->target), stage: 'verify'))) {
            throw new UploadException('conflict', 'verify');
        }
        $this->control?->guard('verify');
        $state['object'] = ['bytes' => $bytes, 'sha256' => $digest, 'etag' => $head->etag(), 'version' => $head->version()];
        $state['evidence'] = null;
        $this->save($state, 'verified');
        $this->metrics['verifySeconds'] += (hrtime(true) - $begin) / 1e9;
    }

    private function checkSource(UploadSource $source, array $state): void
    {
        [$digest] = $this->scan($source, $state['plan']);
        if ($digest !== $state['source']) {
            throw new UploadException('source_changed', 'source');
        }
    }

    private function scan(UploadSource $source, array $plan): array
    {
        $begin = hrtime(true);
        $result = $source->scan($plan);
        $this->control?->guard('source');
        $this->metrics['sourceHashSeconds'] += (hrtime(true) - $begin) / 1e9;
        return $result;
    }

    private function body(UploadSource $source, int $offset, int $bytes, string $expected)
    {
        $body = $source->body($offset, $bytes, $expected);
        $this->metrics['spoolPeakBytes'] = max($this->metrics['spoolPeakBytes'], $bytes);
        return $body;
    }

    private function submitted(int $bytes, bool $repeat): void
    {
        $this->metrics['submittedBytes'] += $bytes;
        if ($repeat) {
            $this->metrics['retransmittedBytes'] += $bytes;
        }
    }

    private function save(array &$state, ?string $phase = null): void
    {
        $state['state'] = $phase ?? $state['state'];
        $this->checkpoint->save($state);
        ++$this->metrics['checkpointWrites'];
        if (!in_array($state['state'], ['initiating', 'completing', 'verified'], true)) {
            $this->report($state, false);
        }
    }

    private function report(array $state, bool $complete): void
    {
        if ($this->control === null) return;
        $plan = $state['plan'];
        $confirmed = $complete ? $plan['bytes'] : array_sum(array_column($state['parts'], 0));
        $elapsed = $this->control->elapsed();
        $speed = $elapsed > 0 && $this->metrics['submittedBytes'] > 0 ? $this->metrics['submittedBytes'] / $elapsed : null;
        $eta = $state['state'] === 'uploading' && $speed !== null && $confirmed > $this->metrics['reusedBytes']
            && $confirmed < $plan['bytes'] ? ($plan['bytes'] - $confirmed) / $speed : null;
        $this->control->report($this->metrics + ['scope' => 'object', 'stage' => $state['state'],
            'confirmedBytes' => $confirmed, 'plannedBytes' => $plan['bytes'], 'confirmedParts' => count($state['parts']),
            'totalParts' => $plan['count'], 'uploadBytesPerSecond' => $speed, 'etaSeconds' => $eta, 'percent' => $complete ? 100 : min(99, 90 * $confirmed / max(1, $plan['bytes']))]);
    }

    private function request(\Closure $call, bool $guard = true)
    {
        if ($guard) $this->control?->guard('request');
        ++$this->metrics['requests'];
        return $call();
    }

    private function retry(\Closure $call, bool $checkAfter = true, ?string $stage = null)
    {
        for ($attempt = 0; ; ++$attempt) {
            if ($stage !== null) $this->control?->guard($stage);
            $this->control?->guard('request');
            try {
                $result = $this->request($call, false);
            } catch (UploadException $error) {
                if ($stage !== null) $this->control?->checkTime($stage);
                $this->control?->checkTime('request');
                if (!$error->retryable() || $attempt >= $this->options->maxRetries()) {
                    throw $error;
                }
                $this->control?->guard('retry');
                $delay = random_int(25000, 50000) * (1 << $attempt);
                while ($delay > 0) {
                    $this->control?->guard('retry');
                    usleep(min(25000, $delay));
                    $delay -= 25000;
                }
                $this->control?->guard('retry');
                continue;
            }
            if ($checkAfter) {
                $this->control?->guard('request');
                if ($stage !== null) $this->control?->guard($stage);
            }
            return $result;
        }
    }
}
