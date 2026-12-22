<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Format\Hls;

use PHPFFMpegExamples\Vod\{MultipartSink, MultipartTransport};
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/examples/vod/MultipartSink.php';

final class MultipartSinkTest extends TestCase
{
    public function testInterleavedTracksAndBoundedWaiters(): void
    {
        $parts = [];
        $pending = 0;
        $transport = $this->createMock(MultipartTransport::class);
        $transport->method('submit')->willReturnCallback(static function ($id, $number, $bytes) use (&$parts, &$pending) {
            self::assertLessThanOrEqual(2, ++$pending);
            $parts[$id][$number] = $bytes;
            return static function () use (&$pending) { --$pending; };
        });
        $transport->method('complete')->willReturnCallback(static function ($id) use (&$parts, &$pending) {
            self::assertSame(0, $pending);
            $bytes = implode('', $parts[$id]);
            return ['lengthBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        });
        $sink = new MultipartSink($transport, 3, 2);
        $sink->begin('v');
        $sink->begin('a');
        $sink->write('v', 0, 'ab');
        $sink->write('a', 0, '123');
        $sink->write('v', 2, 'c');
        self::assertFalse($sink->ready('a', 1));
        $sink->waitOne();
        self::assertTrue($sink->ready('a', 1));
        $sink->write('a', 3, '4');
        $sink->write('v', 3, 'defghijkl');
        $sink->seal('a');
        $sink->seal('v');
        self::assertSame([1 => 'abc', 'def', 'ghi', 'jkl'], $parts['v']);
        self::assertSame([1 => '123', '4'], $parts['a']);
        self::assertSame(hash('sha256', 'abcdefghijkl'), $sink->receipts()['v']['sha256']);
    }

    public function testReattachedUploadVerifiesPrefixAcrossWrites(): void
    {
        $transport = $this->createMock(MultipartTransport::class);
        $transport->expects(self::never())->method('begin');
        $transport->expects(self::once())->method('submit')->with('v', 3, 'gh')->willReturn(static function () {});
        $receipt = ['lengthBytes' => 8, 'sha256' => hash('sha256', 'abcdefgh')];
        $transport->expects(self::once())->method('complete')->with('v')->willReturn($receipt);
        $sink = new MultipartSink($transport, 3);
        $sink->resume('v', [1 => hash('sha256', 'abc'), hash('sha256', 'def')]);
        $sink->write('v', 0, 'abcd');
        $sink->write('v', 4, 'efgh');
        $sink->seal('v');
        self::assertSame(['v' => $receipt], $sink->receipts());
    }

    public function testInvalidPartManifestReservesNothing(): void
    {
        $transport = $this->createMock(MultipartTransport::class);
        $transport->expects(self::never())->method('begin');
        $transport->expects(self::never())->method('submit');
        $sink = new MultipartSink($transport, 3, maxParts: 2);
        $hash = hash('sha256', 'abc');
        foreach ([[], [1 => $hash, $hash, $hash], [2 => $hash, 1 => $hash], [1 => $hash, 3 => $hash],
            [1 => 'invalid'], [1 => null]] as $parts) {
            try {
                $sink->resume('v', $parts);
                self::fail('Invalid prefix accepted');
            } catch (\LengthException|\InvalidArgumentException $error) {
                self::assertStringContainsString('Invalid', $error->getMessage());
            }
        }
        $sink->resume('v', [1 => $hash]);
        $this->expectException(\LogicException::class);
        $sink->begin('v');
    }

    public function testReattachedUploadRejectsDivergentOrShortPrefix(): void
    {
        foreach (['abc', 'abcd', 'abXdefg'] as $bytes) {
            $transport = $this->createMock(MultipartTransport::class);
            $transport->expects(self::never())->method('submit');
            $transport->expects(self::never())->method('complete');
            $transport->expects(self::once())->method('abort');
            $sink = new MultipartSink($transport, 3);
            $sink->resume('v', [1 => hash('sha256', 'abc'), hash('sha256', 'def')]);
            try {
                $sink->write('v', 0, $bytes);
                $sink->seal('v');
                self::fail('Accepted mismatched prefix');
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString('multipart', strtolower($e->getMessage()));
            }
        }
    }

    public function testFailedWaitAbortsOnceAndPreventsCompletion(): void
    {
        $transport = $this->createMock(MultipartTransport::class);
        $transport->method('submit')->willReturn(static function () { throw new \RuntimeException('upload failed'); });
        $transport->expects(self::once())->method('abort');
        $transport->expects(self::never())->method('complete');
        $sink = new MultipartSink($transport, 2, 1);
        $sink->begin('a');
        $sink->write('a', 0, '12');
        try {
            $sink->waitOne();
            self::fail('Expected failed upload');
        } catch (\RuntimeException $e) {
            self::assertSame('upload failed', $e->getMessage());
        }
        $sink->abort();
        $this->expectException(\LogicException::class);
        $sink->receipts();
    }

    public function testOverBudgetUnitIsNotPartiallySubmitted(): void
    {
        $transport = $this->createMock(MultipartTransport::class);
        $transport->expects(self::never())->method('submit');
        $sink = new MultipartSink($transport, 3, 1, 1, 2);
        $sink->begin('v');
        $this->expectException(\LengthException::class);
        $sink->write('v', 0, '1234567');
    }
}
