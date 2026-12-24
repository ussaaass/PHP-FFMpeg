<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Subtitle;

use FFMpeg\Subtitle\SubtitleConverter;
use PHPUnit\Framework\TestCase;

final class SubtitleConverterTest extends TestCase
{
    public function testSpanningChineseSrtOffsetAndMetadata(): void
    {
        $srt = "\xef\xbb\xbf1\r\n00:00:01,250 --> 00:00:02,750\r\n{\\an8}<i>第一行</i>\r\n第二行 & 2 < 3\r\n";
        $result = (new SubtitleConverter())->convert($srt, 'srt', 'zh-1', 'zh-Hans', '中文', 5000, 250, true, true);
        self::assertSame(['id' => 'zh-1', 'language' => 'zh-Hans', 'label' => '中文', 'forced' => true, 'sdh' => true, 'cueCount' => 1], $result['track']);
        self::assertSame("WEBVTT\n\n00:00:01.500 --> 00:00:03.000\n第一行\n第二行 &amp; 2 &lt; 3\n\n", $result['webvtt']);
        self::assertSame(['style_removed'], $result['warnings']);
    }

    public function testVttOverlapsClippingAndStyleLoss(): void
    {
        $text = <<<'VTT'
WEBVTT test

NOTE ignore this

STYLE
::cue { color: lime; }

00:00.000 --> 00:00.500
before

name
00:00.500 --> 00:02.500 align:start
<v Person>Hello &lt;world&gt;</v>

00:02.000 --> 00:00:06.000
overlap

00:05.000 --> 00:06.000
after
VTT;
        $result = (new SubtitleConverter())->convert($text, 'webvtt', 'en', 'en-US', 'English', 4000, -1000);
        self::assertSame(2, $result['dropped']);
        self::assertSame(2, $result['clipped']);
        self::assertSame(2, $result['track']['cueCount']);
        self::assertSame(['style_removed', 'position_removed', 'cues_dropped', 'cues_clipped'], $result['warnings']);
        self::assertSame("WEBVTT\n\n00:00:00.000 --> 00:00:01.500\nHello &lt;world&gt;\n\n00:00:01.000 --> 00:00:04.000\noverlap\n\n", $result['webvtt']);
        $again = (new SubtitleConverter())->convert($result['webvtt'], 'webvtt', 'en', 'en', 'English', 4000);
        self::assertSame($result['webvtt'], $again['webvtt']);
        self::assertSame([], $again['warnings']);
    }

    public function testLiteralTextAndLineBreaksSurviveFormatting(): void
    {
        $srt = "00:00:00,000 --> 00:00:01,000\n<font color=\"blue\">Hello <name></font><br/>A<B and C>D";
        $result = (new SubtitleConverter())->convert($srt, 'srt', 'en', 'en', 'English', 1000);
        self::assertStringContainsString("Hello &lt;name&gt;\nA&lt;B and C&gt;D", $result['webvtt']);
        self::assertSame(['style_removed'], $result['warnings']);
    }

    public function testInvalidCuesAreRejected(): void
    {
        $valid = "00:01.000 --> 00:02.000\nhello";
        foreach (['', "X-TIMESTAMP-MAP=LOCAL:00:00:00.000,MPEGTS:0\n$valid", "00:60.000 --> 01:02.000\nx",
            "00:01.000 --> 00:01.000\nx", "$valid\n$valid", "$valid\n\n00:00.500 --> 00:02.000\nx",
            "00:00.000 --> 00:01.000\n<i></i>", "00:05.000 --> 00:06.000\nx", "$valid\0", "$valid\xff",
            str_repeat('x', 4194305)] as $input) {
            try {
                (new SubtitleConverter())->convert("WEBVTT\n\n".$input, 'webvtt', 'en', 'en', 'English', 5000);
                self::fail('Expected invalid subtitle input');
            } catch (\UnexpectedValueException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testInvalidTrackMetadata(): void
    {
        foreach ([['ass', 'en', 'en', 'English'], ['srt', '../en', 'en', 'English'], ['srt', 'en', 'en/UK', 'English'],
            ['srt', 'en', 'en', "English\n"]] as [$format, $id, $language, $label]) {
            try {
                (new SubtitleConverter())->convert('', $format, $id, $language, $label, 5000);
                self::fail('Expected invalid track');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }
}
