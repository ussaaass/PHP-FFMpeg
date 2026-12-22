<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Format\Hls;

use FFMpeg\Format\Hls\Vod\{TranscodeBudget, TranscodeScheduler};
use PHPUnit\Framework\TestCase;

final class TranscodeSchedulerTest extends TestCase
{
    private const JOB = ['encoderThreads' => ['v' => 1], 'encoderProcesses' => 1, 'stagingBytes' => 1, 'memoryBytesPerPipe' => 0];

    private function queue(): TranscodeScheduler
    {
        return new TranscodeScheduler(new TranscodeBudget(4, 4, 4, 0, 0, 4, 4), maxQueued: 5, maxWaitAdmissions: 2);
    }

    public function testPriorityFifoAndBoundedBackfill(): void
    {
        $q = $this->queue();
        $q->enqueue('large', self::JOB, 4, 0, -1);
        foreach (['a', 'b', 'c'] as $id) $q->enqueue($id, self::JOB, 1, 0, 10);
        $a = $q->next();
        $b = $q->next();
        self::assertSame(['a', 'b'], [$a->id(), $b->id()]);
        $q->enqueue('urgent', self::JOB, 1, 0, PHP_INT_MAX);
        self::assertNull($q->next());
        $q->finish($b);
        self::assertNull($q->next());
        $q->finish($a);
        $large = $q->next();
        self::assertSame('large', $large->id());
        $q->finish($large);
        self::assertSame('c', $q->next()->id());
        self::assertSame('urgent', $q->next()->id());
    }

    public function testSkipBlockedAndCancelQueued(): void
    {
        $q = $this->queue();
        $q->enqueue('active', self::JOB, 2, 0);
        $active = $q->next();
        $q->enqueue('large', self::JOB, 4, 0, 9);
        for ($i = 0; $i < 20; ++$i) self::assertNull($q->next());
        $q->enqueue('small', self::JOB, 1, 0);
        self::assertSame('small', $q->next()->id());
        self::assertTrue($q->cancelQueued('large'));
        self::assertFalse($q->cancelQueued('active'));
        $active->cancel();
        self::assertTrue($active->cancelled());
        self::assertSame(1, $q->status()['available']['memoryBytes']);
        $q->finish($active);
        self::assertSame(3, $q->status()['available']['memoryBytes']);
    }

    public function testPressureHysteresisAndGradualRecovery(): void
    {
        $q = $this->queue();
        foreach (range(0, 3) as $id) $q->enqueue((string) $id, self::JOB, 1, 0);
        $first = $q->next();
        self::assertSame('0', $first->id());
        $q->feedback(0.9, 0);
        $q->feedback(0, 1);
        self::assertFalse($first->cancelled());
        self::assertSame(2, $q->status()['limit']);
        foreach ([0.7, 0.7, 0.8, 0.7, 0.7] as $load) {
            $q->feedback(0, $load);
            self::assertNull($q->next());
        }
        $q->feedback(0, 0.7);
        self::assertSame('1', $q->next()->id());
        self::assertNull($q->next());
        for ($i = 0; $i < 3; ++$i) $q->feedback(0, 0);
        self::assertSame(3, $q->status()['limit']);
        for ($i = 0; $i < 12; ++$i) $q->feedback(0, 0);
        self::assertSame(4, $q->status()['limit']);
        $this->expectException(\InvalidArgumentException::class);
        $q->feedback(NAN, 0);
    }

    public function testStaleFinishAndWorkerFailure(): void
    {
        $q = $this->queue();
        $idle = $q->status();
        $q->enqueue('same', self::JOB, 1, 0);
        $old = $q->next();
        $q->finish($old);
        $q->enqueue('same', self::JOB, 1, 0);
        try {
            $q->runNext(static function ($current) use ($q, $old) {
                $old->cancel();
                self::assertFalse($current->cancelled());
                $q->finish($old);
            });
            self::fail('Stale finish accepted.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('stale', $e->getMessage());
        }
        self::assertSame($idle, $q->status());
        self::assertFalse($q->runNext(static fn () => self::fail()));
    }

    public function testRejectImpossibleDuplicateAndFullQueue(): void
    {
        $q = $this->queue();
        try {
            $q->enqueue('bad', self::JOB, 5, 0);
            self::fail('Impossible job queued.');
        } catch (\LengthException $e) {
            self::assertSame(0, $q->status()['queued']);
        }
        foreach (range(1, 5) as $id) $q->enqueue((string) $id, self::JOB, 1, 0);
        try {
            $q->enqueue('1', self::JOB, 1, 0);
            self::fail('Duplicate job queued.');
        } catch (\LogicException $e) {
            self::assertSame(5, $q->status()['queued']);
        }
        $this->expectException(\OverflowException::class);
        $q->enqueue('6', self::JOB, 1, 0);
    }
}
