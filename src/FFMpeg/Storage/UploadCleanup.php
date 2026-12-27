<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Explicit disposal of one authenticated upload. Completed objects are always retained. */
final class UploadCleanup
{
    public function __construct(private AbortableObjectStorage $storage)
    {
    }

    public function previewCleanup(UploadCheckpoint $checkpoint): array
    {
        $phase = $checkpoint->status()->state();
        return ['state' => $phase, 'remoteObjectDeletion' => false,
            'abortCandidate' => in_array($phase, ['uploading', 'aborting'], true),
            'localRelease' => in_array($phase, ['new', 'ready', 'verified', 'aborted'], true)];
    }

    /** Release the local task record only, with the same lock used by upload/abort. */
    public function cleanup(UploadCheckpoint $checkpoint): void { $checkpoint->releaseLocal(); }

    /** Abandon one incomplete multipart session. Never infer successful abort from absence alone. */
    public function abandon(ObjectTarget $target, UploadCheckpoint $checkpoint): string
    {
        return $checkpoint->exclusive(function (?array $state) use ($target, $checkpoint): string {
            if ($state === null) throw new UploadException('cleanup_protected', 'abort');
            $binding = hash('sha256', json_encode([$this->storage->identity(), $target->bucket(), $target->key(),
                $state['plan'], $state['source']], JSON_THROW_ON_ERROR));
            if ($binding !== $state['binding'] || !in_array($state['state'], ['uploading', 'aborting', 'aborted'], true)) {
                throw new UploadException('cleanup_protected', 'abort');
            }
            if ($state['state'] === 'aborted') return 'aborted';
            if ($this->storage->head($target) !== null) throw new UploadException('cleanup_protected', 'abort');
            $id = $state['upload'];
            try {
                $this->storage->listParts($target, $id, null);
            } catch (UploadException $error) {
                if ($error->reason() === 'missing_upload') return 'abort_unknown';
                throw $error;
            }
            $state['schema'] = 'f25/2';
            $state['evidence'] = null;
            $state['state'] = 'aborting';
            $checkpoint->save($state);
            $acknowledged = false;
            try {
                $this->storage->abortMultipart($target, $id);
                $acknowledged = true;
            } catch (UploadException $error) {
                if (!$error->retryable() && $error->reason() !== 'missing_upload') throw $error;
            }
            try {
                $this->storage->listParts($target, $id, null);
            } catch (UploadException $error) {
                if ($error->reason() !== 'missing_upload') throw $error;
                if ($acknowledged && $this->storage->head($target) === null) {
                    $state['state'] = 'aborted';
                    $checkpoint->save($state);
                    return 'aborted';
                }
            }
            return 'abort_unknown';
        });
    }
}
