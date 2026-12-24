<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Inspection\MediaInspector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class MediaInspectorTest extends TestCase
{
    private string $path;
    private array $helpers = [];
    private ?string $subtitle = null;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'inspect-');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
        foreach ($this->helpers as $helper) unlink($helper);
        if ($this->subtitle) unlink($this->subtitle);
    }

    private function make(array $options): void
    {
        (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=160x90:rate=25',
            ...$options, '-c:v', 'libx264', '-preset', 'ultrafast', '-movflags', '+faststart', '-f', 'mp4', $this->path]))->mustRun();
    }

    private function wrapper(string $body): string
    {
        $path = tempnam(sys_get_temp_dir(), 'inspect-wrapper-');
        file_put_contents($path, "#!/bin/sh\n".$body);
        chmod($path, 0700);
        $this->helpers[] = $path;
        return $path;
    }

    public function testModesAndTruncation(): void
    {
        $this->make(['-frames:v', '300', '-vf', 'setsar=2/1']);
        $quick = (new MediaInspector(ffmpeg: 'unavailable-decoder'))->inspect($this->path);
        self::assertCount(1, $quick['streams']);
        self::assertNull($quick['streams'][0]['packets']);
        self::assertSame(320, $quick['streams'][0]['display']['width']);
        self::assertSame(12.0, $quick['streams'][0]['durationSeconds']);
        $inspector = new MediaInspector();
        foreach ([MediaInspector::SAMPLE => 256, MediaInspector::PACKETS => 300, MediaInspector::DECODE => 300] as $mode => $count) {
            $result = $inspector->inspect($this->path, $mode);
            self::assertSame($count, $result['streams'][0]['packets']['count']);
            self::assertSame($mode === MediaInspector::DECODE, $result['decoded']);
        }
        $handle = fopen($this->path, 'r+b');
        ftruncate($handle, intdiv(filesize($this->path), 2));
        fclose($handle);
        $this->expectException(\UnexpectedValueException::class);
        $inspector->inspect($this->path, MediaInspector::DECODE);
    }

    public function testProbeFailureMalformedJsonAndTimeoutAreRejected(): void
    {
        $this->make(['-frames:v', '2']);
        $failed = new MediaInspector(ffprobe: $this->wrapper('exit 7'));
        $this->expectException(\UnexpectedValueException::class);
        $failed->inspect($this->path);
    }

    public function testMalformedJsonAndProbeTimeoutDoNotReturnPartialReports(): void
    {
        $this->make(['-frames:v', '2']);
        $malformed = new MediaInspector(ffprobe: $this->wrapper("printf '{'"));
        $this->expectException(\JsonException::class);
        $malformed->inspect($this->path);
    }

    public function testProbeTimeoutIsRejected(): void
    {
        $this->make(['-frames:v', '2']);
        $timeout = new MediaInspector(ffprobe: $this->wrapper('sleep 2'), timeout: 0.05);
        $this->expectException(\RuntimeException::class);
        $timeout->inspect($this->path);
    }

    public function testUnknownPacketDurationRemainsUnknown(): void
    {
        $this->make(['-frames:v', '2']);
        $probe = $this->wrapper('case "$*" in *packet=stream_index*) printf "stream_index=0|duration=N/A|flags=K\\n" ;; *) exec ffprobe "$@" ;; esac');
        $stats = (new MediaInspector(ffprobe: $probe))->inspect($this->path, MediaInspector::PACKETS)['streams'][0]['packets'];
        self::assertSame(1, $stats['count']);
        self::assertSame(1, $stats['unknownDurations']);
        self::assertNull($stats['minTicks']);
        self::assertNull($stats['maxTicks']);
    }

    public function testMalformedPacketOutputIsRejected(): void
    {
        $this->make(['-frames:v', '2']);
        $probe = $this->wrapper('case "$*" in *packet=stream_index*) printf "not-a-packet\\n" ;; *) exec ffprobe "$@" ;; esac');
        $this->expectException(\UnexpectedValueException::class);
        (new MediaInspector(ffprobe: $probe))->inspect($this->path, MediaInspector::PACKETS);
    }

    public function testVariableDurationsAndLanguages(): void
    {
        $this->make(['-f', 'lavfi', '-i', 'anullsrc=r=48000', '-map', '0:v', '-map', '1:a', '-map', '1:a',
            '-t', '2', '-vf', 'select=not(eq(mod(n\,3)\,1))', '-fps_mode', 'vfr',
            '-x264-params', 'colorprim=bt2020:transfer=smpte2084:colormatrix=bt2020nc',
            '-metadata:s:a:0', 'language=eng', '-metadata:s:a:1', 'language=fra', '-c:a', 'aac']);
        $streams = (new MediaInspector())->inspect($this->path, MediaInspector::PACKETS)['streams'];
        self::assertSame([0, 1, 2], array_column($streams, 'index'));
        self::assertSame('eng', $streams[1]['tags']['language']);
        self::assertSame('fra', $streams[2]['tags']['language']);
        self::assertSame('smpte2084', $streams[0]['color_transfer']);
        $stats = $streams[0]['packets'];
        self::assertGreaterThan($stats['minTicks'], $stats['maxTicks']);
        self::assertGreaterThan(0, $streams[2]['packets']['count']);
        $sampled = (new MediaInspector())->inspect($this->path, MediaInspector::SAMPLE)['streams'];
        self::assertLessThanOrEqual(256, array_sum(array_map(static fn (array $stream): int => $stream['packets']['count'], $sampled)));
    }

    public function testSubtitleIsReturnedButMarkedUnvalidated(): void
    {
        $this->subtitle = tempnam(sys_get_temp_dir(), 'inspect-subtitle-');
        file_put_contents($this->subtitle, "1\n00:00:00,000 --> 00:00:00,500\nCaption\n");
        (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=160x90:rate=25',
            '-i', $this->subtitle, '-map', '0:v', '-map', '1:0', '-t', '1', '-c:v', 'libx264', '-preset', 'ultrafast',
            '-c:s', 'mov_text', '-f', 'mp4', $this->path]))->mustRun();
        $streams = (new MediaInspector())->inspect($this->path)['streams'];
        $subtitle = array_values(array_filter($streams, static fn (array $stream): bool => $stream['codec_type'] === 'subtitle'))[0];
        self::assertFalse($subtitle['subtitleValidated']);
        self::assertNull($subtitle['packets']);
    }

    public function testRotationAndUnknownGeometry(): void
    {
        $video = ['codec_type' => 'video', 'width' => 720, 'height' => 576, 'side_data_list' => [['rotation' => -90]]];
        self::assertNull(MediaInspector::display($video));
        self::assertSame(['width' => 576, 'height' => 768, 'rotation' => 270], MediaInspector::display($video + ['sample_aspect_ratio' => '16:15']));
    }
}
