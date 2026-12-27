<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

final class MultipartUploader
{
    public function __construct(private ObjectStorage $storage, private ?UploadOptions $options = null)
    {
        $this->options ??= new UploadOptions();
    }

    /** A new job requires a checkpoint; reuse is always explicit via resume(). */
    public function upload(string $file, ObjectTarget $target, UploadCheckpoint $checkpoint, ?string $expectedSha256 = null, ?TransferControl $control = null): UploadResult
    {
        return $this->run($file, $target, $checkpoint, $expectedSha256, false, $control);
    }

    public function resume(string $file, ObjectTarget $target, UploadCheckpoint $checkpoint, ?string $expectedSha256 = null, ?TransferControl $control = null): UploadResult
    {
        return $this->run($file, $target, $checkpoint, $expectedSha256, true, $control);
    }

    private function run(string $file, ObjectTarget $target, UploadCheckpoint $checkpoint, ?string $expectedSha256, bool $resume, ?TransferControl $control): UploadResult
    {
        return $checkpoint->exclusive(function (?array $state) use ($file, $target, $checkpoint, $expectedSha256, $resume, $control): UploadResult {
            if (($state !== null) !== $resume) {
                throw new UploadException($resume ? 'missing_job' : 'existing_job', 'checkpoint');
            }
            $transfer = new UploadTransfer($this->storage, $this->options, $target, $checkpoint, $control);
            return $transfer->run(new UploadSource($file, $control), $state, $expectedSha256);
        });
    }
}
