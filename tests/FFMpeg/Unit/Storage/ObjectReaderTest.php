<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Storage;

use FFMpeg\Storage\{ObjectRange, ObjectReader, ObjectReceipt, ObjectTarget, RangeObjectStorage, TransferControl, UploadException};
use PHPUnit\Framework\TestCase;

final class ObjectReaderTest extends TestCase
{
    /** @dataProvider invalidRange */
    public function testInvalidRange($offset, $length): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ObjectRange($offset, $length);
    }

    public static function invalidRange(): array
    {
        return [[-1, 2], [0, 0], [PHP_INT_MAX, 1], [1, PHP_INT_MAX], ['1e2', 1], [0.0, 1], ['9223372036854775808', 1]];
    }

    public function testShortReadRetriesBeforeAnyDelivery(): void
    {
        $storage = $this->createMock(RangeObjectStorage::class);
        $read = $invocations = 0;
        $bytes = '';
        $storage->expects(self::exactly(2))->method('readRange')->willReturnCallback(
            static function ($target, $receipt, $range, $consume) use (&$read, &$bytes): void {
                self::assertSame('', $bytes);
                self::assertSame('1', $receipt->version());
                $consume(++$read === 1 ? 'BCD' : 'BCDE');
            });
        $result = (new ObjectReader($storage))->read(new ObjectTarget('test-bucket', 'sample'),
            new ObjectReceipt(5, '"sample"', '1', null), new ObjectRange(1, 4),
            static function ($chunk) use (&$bytes, &$invocations): void { $bytes .= $chunk; ++$invocations; });
        self::assertSame('BCDE', $bytes);
        self::assertSame(1, $invocations);
        self::assertSame(7, $result['receivedBytes']);
        self::assertSame(3, $result['retryBytes']);
        self::assertSame(4, $result['spoolPeakBytes']);
    }

    public function testCallbacksAreNeverRetried(): void
    {
        $storage = $this->createMock(RangeObjectStorage::class);
        $storage->expects(self::once())->method('readRange')->willReturnCallback(
            static function ($target, $receipt, $range, $consume): void { $consume(str_repeat('A', 70000)); });
        $error = new \RuntimeException('consumer');
        try {
            (new ObjectReader($storage))->read(new ObjectTarget('test-bucket', 'sample'), new ObjectReceipt(70000, '"sample"', '1', null),
                new ObjectRange(0, 70000), static function () use ($error): void { throw $error; });
            self::fail('Consumer exception swallowed');
        } catch (\RuntimeException $actual) {
            self::assertSame($error, $actual);
        }
    }

    /** @dataProvider rangeDeadlines */
    public function testDeadlineAtDeliveryBoundary(bool $insideConsumer): void
    {
        $now = 0;
        $progress = [];
        $control = new TransferControl(seconds: 1, observe: static function ($event) use (&$progress): void {
            $progress[] = $event['percent'];
        }, clock: static function () use (&$now): int { return $now; });
        $storage = $this->createMock(RangeObjectStorage::class);
        $storage->expects(self::once())->method('readRange')->willReturnCallback(
            static function ($target, $receipt, $range, $consume) use (&$now, $insideConsumer): void {
                $consume('B');
                if (!$insideConsumer) $now = 1000000000;
            });
        try {
            (new ObjectReader($storage))->read(new ObjectTarget('test-bucket', 'sample'), new ObjectReceipt(2, '"sample"', '1', null),
                new ObjectRange(1, 1), static function () use (&$now): void { $now = 1000000000; }, $control);
            self::fail('Deadline ignored');
        } catch (UploadException $error) {
            self::assertSame('deadline', $error->reason());
            self::assertSame($insideConsumer ? 1 : 0, $error->metrics()['deliveredBytes']);
            self::assertNotContains(100, $progress);
        }
    }

    public static function rangeDeadlines(): array { return [[false], [true]]; }

    public function testStopAcknowledgesExactlyOneChunk(): void
    {
        $storage = $this->createMock(RangeObjectStorage::class);
        $storage->expects(self::once())->method('readRange')->willReturnCallback(
            static function ($target, $receipt, $range, $consume): void { $consume(str_repeat('A', 70000)); });
        $chunks = [];
        $result = (new ObjectReader($storage))->read(new ObjectTarget('test-bucket', 'sample'),
            new ObjectReceipt(70000, '"sample"', '1', null), new ObjectRange(0, 70000),
            static function ($chunk) use (&$chunks): bool {
                $chunks[] = strlen($chunk);
                return false;
            });
        self::assertSame([65536], $chunks);
        self::assertSame(65536, $result['deliveredBytes']);
        self::assertSame(70000, $result['validatedBytes']);
        self::assertFalse($result['complete']);
    }

    public function testBudgetIsCheckedBeforeNetworkAccess(): void
    {
        $storage = $this->createMock(RangeObjectStorage::class);
        $storage->expects(self::never())->method('head');
        $storage->expects(self::never())->method('readRange');
        $this->expectExceptionMessage('range_bounds');
        (new ObjectReader($storage, maxRangeBytes: 2))->read(new ObjectTarget('test-bucket', 'sample'),
            new ObjectReceipt(3, '"sample"', '1', null), new ObjectRange(0, 3),
            static function (): void { self::fail('Over-budget range delivered'); }, requireCurrent: true);
    }

    public function testCancellationDuringReadDiscardsStagedBytes(): void
    {
        $storage = $this->createMock(RangeObjectStorage::class);
        $cancelled = false;
        $storage->expects(self::once())->method('readRange')->willReturnCallback(
            static function ($target, $receipt, $range, $consume) use (&$cancelled): void {
                $consume('A');
                $cancelled = true;
                $consume('B');
            });
        $control = new TransferControl(static function () use (&$cancelled) { return $cancelled ? 'cancelled' : null; });
        try {
            (new ObjectReader($storage))->read(new ObjectTarget('test-bucket', 'sample'), new ObjectReceipt(2, '"sample"', '1', null),
                new ObjectRange(0, 2), static function (): void { self::fail('Partial delivery'); }, $control);
            self::fail('Cancellation ignored');
        } catch (UploadException $error) {
            self::assertSame('cancelled', $error->reason());
            self::assertSame(0, $error->metrics()['deliveredBytes']);
        }
    }

    public function testCurrentModeDiscardsReadAfterReplacement(): void
    {
        $storage = $this->createMock(RangeObjectStorage::class);
        $old = new ObjectReceipt(2, '"sample"', '1', null);
        $storage->expects(self::exactly(2))->method('head')->willReturnOnConsecutiveCalls($old, new ObjectReceipt(2, '"sample"', '01', null));
        $storage->expects(self::once())->method('readRange')->willReturnCallback(
            static function ($target, $receipt, $range, $consume): void { $consume('B'); });
        $this->expectExceptionMessage('conflict');
        (new ObjectReader($storage))->read(new ObjectTarget('test-bucket', 'sample'), $old, new ObjectRange(1, 1),
            static function (): void { self::fail('Late replacement data exposed'); }, requireCurrent: true);
    }
}
