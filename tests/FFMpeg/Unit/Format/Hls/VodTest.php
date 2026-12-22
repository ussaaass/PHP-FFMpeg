<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Format\Hls;

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\KeyMaterial;
use FFMpeg\Format\Hls\Vod\{ClosedUnit, DeliverySink, MediaIndex, PackagingSession, PlaylistRenderer, ReleasePlan, SealedObjectSink, VodPackager};
use PHPUnit\Framework\TestCase;

final class VodTest extends TestCase
{
    private const VIDEO = ['codec' => 'avc1.42c01e', 'resolution' => '320x180', 'timescale' => 25, 'bandwidth' => 500000];

    private function plan(): ReleasePlan
    {
        return new ReleasePlan('r1', ['v' => self::VIDEO], 'single', true);
    }

    public function testProtectedSessionReleasesKeyOnAbortAndEncoderFailure(): void
    {
        foreach ([1, 2] as $revision) {
            $sink = $this->createMock(DeliverySink::class);
            $sink->expects(self::once())->method('abort');
            $sink->expects(self::never())->method('begin');
            $key = new KeyMaterial(random_bytes(32));
            $reference = \WeakReference::create($key);
            $session = (new VodPackager())->openExperimentalProtected($this->plan(), $sink, $key, revision: $revision);
            unset($key);
            self::assertNotNull($reference->get());
            if ($revision === 1) {
                $session->abort();
            } else {
                try {
                    $session->finish(1, true);
                    self::fail('Failed encoder accepted');
                } catch (\UnexpectedValueException $error) {
                    self::assertSame('Incomplete release.', $error->getMessage());
                }
            }
            self::assertNull($reference->get());
            $session->abort();
        }
    }

    public function testUnknownRevisionStopsBeforeDelivery(): void
    {
        $sink = $this->createMock(DeliverySink::class);
        $sink->expects(self::never())->method('begin');
        $this->expectException(\InvalidArgumentException::class);
        (new VodPackager())->openExperimentalProtected($this->plan(), $sink, new KeyMaterial(random_bytes(32)), revision: 3);
    }

    public function testBackpressureDoesNotReadInputOrStartAnObject(): void
    {
        $sink = $this->createMock(DeliverySink::class);
        $sink->expects(self::once())->method('ready')->with('r1/v/0.m4s', 12)->willReturn(false);
        $sink->expects(self::never())->method('begin');
        $sink->expects(self::once())->method('abort');
        $session = (new VodPackager())->openClear($this->plan(), $sink);
        self::assertSame(PackagingSession::WOULD_BLOCK, $session->pushInit('v', new ClosedUnit('not-present.mp4', 12)));
        $session->abort();
        $session->abort();
        $this->expectException(\LogicException::class);
        $session->finish(0, true);
    }

    public function testMissingInitAbortsBeforeReservation(): void
    {
        $sink = $this->createMock(DeliverySink::class);
        $sink->expects(self::never())->method('ready');
        $sink->expects(self::once())->method('abort');
        $session = (new VodPackager())->openClear($this->plan(), $sink);
        $this->expectException(\UnexpectedValueException::class);
        $session->pushSegment('v', 0, new ClosedUnit('missing.m4s', 32), 0, 80);
    }

    public function testFailedEncoderCannotConfirmObjects(): void
    {
        $sink = $this->createMock(DeliverySink::class);
        $sink->expects(self::never())->method('receipts');
        $sink->expects(self::once())->method('abort');
        $this->expectException(\UnexpectedValueException::class);
        (new VodPackager())->openClear($this->plan(), $sink)->finish(1, true);
    }

    public function testDiskBudgetIsSharedAcrossOpenTracks(): void
    {
        $sink = new class(5) extends SealedObjectSink {
            protected function submit(string $objectId, $stream): array { throw new \LogicException(); }
            protected function discard(): void {}
        };
        $sink->begin('one');
        $sink->begin('two');
        $sink->write('one', 0, '1234');
        $this->expectException(\RuntimeException::class);
        try {
            $sink->write('two', 0, '56');
        } finally {
            $sink->abort();
        }
    }

    public function testRejectsInvalidGrouping(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ReleasePlan('r1', ['v' => self::VIDEO], 'bytes', true, 0);
    }

    public function testRejectsUnknownProtectionOption(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ReleasePlan('r1', ['v' => self::VIDEO + ['encrypted' => true]], 'single', true);
    }

    public function testMeasuredBandwidthUsesSelectedWindowsAndExcludesInit(): void
    {
        $audio = ['codec' => 'mp4a.40.2', 'timescale' => 48000, 'bandwidth' => 128000, 'channels' => 1, 'default' => false];
        $spec = ['v' => self::VIDEO, 'a' => $audio + ['name' => 'English', 'language' => 'en'],
            'b' => $audio + ['name' => 'French', 'language' => 'fr']];
        $tracks = $sizes = [];
        foreach (['v' => [[4, 100], [1, 100], [1, 300]], 'a' => [[3, 600], [3, 300]], 'b' => [[3, 500], [3, 500]]] as $id => $parts) {
            $key = "r1/$id/0.m4s";
            $offset = 10000;
            $track = $spec[$id] + ['durationTicks' => 0, 'init' => ['objectId' => $key, 'offsetBytes' => 0, 'lengthBytes' => $offset]];
            foreach ($parts as $i => [$seconds, $bytes]) {
                $ticks = $seconds * $track['timescale'];
                $track['segments'][] = ['objectId' => $key, 'offsetBytes' => $offset, 'lengthBytes' => $bytes,
                    'sequence' => $i, 'durationTicks' => $ticks, 'presentationStartTicks' => $track['durationTicks']];
                $offset += $bytes;
                $track['durationTicks'] += $ticks;
            }
            $tracks[$id] = $track;
            $sizes[$key] = $offset;
        }
        $index = new MediaIndex(new ReleasePlan('r1', $spec, 'single', true), $tracks, $sizes);
        $resolve = static fn ($kind, $id) => '/'.$id;
        $renderer = new PlaylistRenderer(measuredBandwidth: true);
        $selection = ['v', 'a', 'b'];
        $master = $renderer->renderMaster($index, $selection, $resolve);
        // The last two one-second segments qualify together. Audio peak and mean come from different tracks.
        self::assertStringContainsString('BANDWIDTH=3200,AVERAGE-BANDWIDTH=2001,', $master);
        self::assertSame($master, $renderer->render($index, $selection, $resolve)['master']);
        self::assertStringContainsString('BANDWIDTH=1600,AVERAGE-BANDWIDTH=1200,', $renderer->renderMaster($index, ['a'], $resolve));
        self::assertStringContainsString('BANDWIDTH=1600,AVERAGE-BANDWIDTH=667,', $renderer->renderMaster($index, ['v'], $resolve));
        self::assertStringContainsString('BANDWIDTH=628000,CODECS=', (new PlaylistRenderer())->renderMaster($index, $selection, $resolve));
    }

    public function testLargeOffsetsUseOneResolvedUriPerObject(): void
    {
        $key = 'r1/v/0.m4s';
        $track = self::VIDEO + ['durationTicks' => 160, 'packetTicks' => 160,
            'init' => ['objectId' => $key, 'offsetBytes' => 0, 'lengthBytes' => 100],
            'segments' => []];
        foreach ([0, 1] as $i) {
            $track['segments'][] = ['sequence' => 65536 + $i, 'packetTicks' => 80, 'startTicks' => 80 * $i,
                'objectId' => $key, 'offsetBytes' => 100 + $i * 4294967296, 'lengthBytes' => 4294967296,
                'presentationStartTicks' => $i * 80, 'durationTicks' => 80, 'playlistTicks' => 80];
        }
        $index = new MediaIndex($this->plan(), ['v' => $track], [$key => 8589934692]);
        $index = MediaIndex::fromJson($index->toJson(), 'r1', 'clear');
        self::assertNull((new PlaylistRenderer())->aacTiming($index, ['v']));
        $calls = 0;
        $result = (new PlaylistRenderer())->render($index, ['v'], static function ($kind, $id) use (&$calls) {
            ++$calls;
            return '/'.$id.'?epoch=2';
        });
        self::assertSame(2, $calls);
        self::assertStringContainsString('#EXT-X-BYTERANGE:4294967296@4294967396', $result['media']['v']);
        $this->expectException(\InvalidArgumentException::class);
        (new PlaylistRenderer())->render($index, ['v'], static fn () => "x\n#EXT-X-ENDLIST");
    }
}
