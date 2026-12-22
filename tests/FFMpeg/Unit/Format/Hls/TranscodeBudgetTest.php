<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Format\Hls;

use FFMpeg\Format\Hls\Vod\TranscodeBudget;
use PHPUnit\Framework\TestCase;

final class TranscodeBudgetTest extends TestCase
{
    private const JOB = ['encoderThreads' => ['video' => 1, 'audio' => 1, 'copy' => 0],
        'hardwareEncoders' => ['video' => 'h264_videotoolbox'], 'hardwareDecodeProcesses' => 1,
        'encoderProcesses' => 2, 'stagingBytes' => 100, 'memoryBytesPerPipe' => 10];

    public function testEachLimitBlocksWithoutPartialReservation(): void
    {
        $cost = [1, 2, 3, 1, 1, 80, 100];
        foreach ($cost as $i => $value) {
            $limits = array_map(static fn ($n) => 2 * $n, $cost);
            $limits[$i] = $value;
            $budget = new TranscodeBudget(...$limits);
            $idle = $budget->available();
            self::assertTrue($budget->tryAcquire('first', self::JOB, 50, 2));
            $remaining = $budget->available();
            self::assertSame(0, array_values($remaining)[$i]);
            self::assertFalse($budget->tryAcquire('next', self::JOB, 50, 2));
            self::assertSame($remaining, $budget->available());
            $budget->release('first');
            self::assertSame($idle, $budget->available());
            self::assertTrue($budget->tryAcquire('next', self::JOB, 50, 2));
        }
    }

    public function testPermanentLimitAndOverflowWhileBusy(): void
    {
        $budget = new TranscodeBudget(1, 2, 3, 1, 1, 80, 100);
        $budget->tryAcquire('first', self::JOB, 50, 2);
        foreach ([[51, 2], [PHP_INT_MAX, 2], [50, PHP_INT_MAX]] as [$memory, $extra]) {
            try {
                $budget->tryAcquire('next', self::JOB, $memory, $extra);
                self::fail('Impossible job queued.');
            } catch (\LengthException $error) {
                self::assertStringContainsString('budget', $error->getMessage());
            }
        }
        self::assertSame([0, 0, 0, 0, 0, 0, 0], array_values($budget->available()));
    }

    public function testCopyOnlyAndOutOfOrderRelease(): void
    {
        $job = ['encoderThreads' => ['v' => 0], 'encoderProcesses' => 1, 'memoryBytesPerPipe' => 0, 'stagingBytes' => 100];
        $budget = new TranscodeBudget(2, 2, 0, 0, 0, 30, 200);
        self::assertTrue($budget->tryAcquire('a', $job, 10, 0));
        self::assertTrue($budget->tryAcquire('b', $job, 20, 0));
        try {
            $budget->tryAcquire('a', $job, 15, 0);
            self::fail('Duplicate job accepted.');
        } catch (\LogicException $e) {
            self::assertSame(0, $budget->available()['memoryBytes']);
        }
        $budget->release('b');
        self::assertSame(20, $budget->available()['memoryBytes']);
        $this->expectException(\LogicException::class);
        $budget->release('b');
    }

    public function testInvalidSnapshot(): void
    {
        $budget = new TranscodeBudget(1, 2, 3, 1, 1, 80, 100);
        $idle = $budget->available();
        foreach (['memoryBytesPerPipe' => -1, 'hardwareDecodeProcesses' => null, 'hardwareEncoders' => null,
            'encoderThreads' => ['video' => 0], 'encoderProcesses' => 0] as $field => $bad) {
            try {
                $budget->tryAcquire('bad', [$field => $bad] + self::JOB, 50, 2);
                self::fail("Accepted invalid $field.");
            } catch (\InvalidArgumentException $error) {
                self::assertSame($idle, $budget->available());
            }
        }
    }
}
