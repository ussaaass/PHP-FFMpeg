<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Storage;

use FFMpeg\Storage\{AbortableObjectStorage, MultipartUploader, ObjectTarget, PartPage, TransferControl, UploadCheckpoint, UploadCleanup, UploadException, UploadOptions};
use PHPUnit\Framework\TestCase;

final class UploadCleanupTest extends TestCase
{
    public function testCleanupDoesNotEnterAnActiveUploadLock(): void
    {
        $dir = sys_get_temp_dir().'/f25-cleanup-lock-'.bin2hex(random_bytes(10));
        mkdir($dir, 0700);
        $key = random_bytes(32);
        $active = new UploadCheckpoint($dir, 'active', $key);
        $sameJob = new UploadCheckpoint($dir, 'active', $key);
        $storage = $this->createMock(AbortableObjectStorage::class);
        $storage->expects(self::never())->method('abortMultipart');
        $cleanup = new UploadCleanup($storage);
        try {
            $active->exclusive(static function () use ($cleanup, $sameJob): void {
                try {
                    $cleanup->cleanup($sameJob);
                    self::fail('Cleanup acquired an active lock');
                } catch (UploadException $error) {
                    self::assertSame('busy', $error->reason());
                }
            });
            $cleanup->cleanup($sameJob);
            self::assertFileExists($dir.'/active.lock');
        } finally {
            foreach (glob($dir.'/*') as $file) unlink($file);
            rmdir($dir);
        }
    }

    /** @dataProvider abortOutcomes */
    public function testPausedSessionCanOnlyBeDisposedWithOwnedTarget(bool $lost): void
    {
        $dir = sys_get_temp_dir().'/f25-abort-'.bin2hex(random_bytes(10));
        mkdir($dir, 0700);
        $source = $dir.'/source';
        file_put_contents($source, 'fixture');
        $checkpoint = new UploadCheckpoint($dir, 'job', str_repeat('test', 8));
        $target = new ObjectTarget('test-bucket', 'owned');
        $storage = $this->createMock(AbortableObjectStorage::class);
        $storage->method('identity')->willReturn('fixture');
        $storage->expects(self::exactly($lost ? 2 : 3))->method('head')->willReturn(null);
        $storage->expects(self::once())->method('initiate')->willReturn('owned-id');
        $storage->expects(self::never())->method('uploadPart');
        $storage->expects(self::never())->method('complete');
        $lists = 0;
        $storage->expects(self::exactly(2))->method('listParts')->with($target, 'owned-id', null)->willReturnCallback(
            static function () use (&$lists): PartPage {
                if (++$lists === 2) throw new UploadException('missing_upload', 'list');
                return new PartPage([], null);
            });
        $storage->expects(self::once())->method('abortMultipart')->with($target, 'owned-id')->willReturnCallback(
            static function () use ($lost): void { if ($lost) throw new UploadException('transport_error', 'abort', true); });
        $cleanup = new UploadCleanup($storage);
        try {
            $paused = false;
            $control = new TransferControl(static function () use (&$paused) { return $paused ? 'paused' : null; },
                observe: static function ($event) use (&$paused) { $paused = $event['stage'] === 'uploading'; });
            try {
                (new MultipartUploader($storage, new UploadOptions(1)))->upload($source, $target, $checkpoint, null, $control);
                self::fail('Pause not applied');
            } catch (UploadException $error) {
                self::assertSame('paused', $error->reason());
            }
            try {
                $cleanup->abandon(new ObjectTarget('test-bucket', 'foreign'), $checkpoint);
                self::fail('Foreign target admitted');
            } catch (UploadException $error) {
                self::assertSame('cleanup_protected', $error->reason());
            }
            self::assertSame($lost ? 'abort_unknown' : 'aborted', $cleanup->abandon($target, $checkpoint));
            self::assertSame($lost ? 'aborting' : 'aborted', $checkpoint->status()->state());
            if ($lost) {
                try {
                    $cleanup->cleanup($checkpoint);
                    self::fail('Ambiguous record was released');
                } catch (UploadException $error) {
                    self::assertSame('cleanup_protected', $error->reason());
                }
            } else {
                $cleanup->cleanup($checkpoint);
                self::assertSame('new', $checkpoint->status()->state());
                self::assertFileExists($dir.'/job.lock');
            }
            self::assertSame('fixture', file_get_contents($source));
        } finally {
            foreach (glob($dir.'/*') as $file) unlink($file);
            rmdir($dir);
        }
    }

    public static function abortOutcomes(): array { return [[false], [true]]; }
}
