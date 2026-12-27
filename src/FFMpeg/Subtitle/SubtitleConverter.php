<?php

declare(strict_types=1);

namespace FFMpeg\Subtitle;

/** Convert one external text track to a standalone, zero-based WebVTT resource. */
final class SubtitleConverter
{
    public function convert(string $contents, string $format, string $id, string $language, string $label,
        int $durationMs, int $offsetMs = 0, bool $forced = false, bool $sdh = false): array
    {
        if (!in_array($format, ['srt', 'webvtt'], true) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id)
            || !preg_match('/^[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8})*$/D', $language) || strlen($language) > 63
            || trim($label) === '' || strlen($label) > 256 || !preg_match('/^[^\x00-\x1f\x7f]+$/uD', $label)
            || $durationMs < 1 || $durationMs > 86400000 || abs($offsetMs) > 86400000) {
            throw new \InvalidArgumentException('Invalid subtitle track settings.');
        }
        if (strlen($contents) > 4194304 || !preg_match('//u', $contents) || str_contains($contents, "\0")) {
            throw new \UnexpectedValueException('Expected UTF-8 subtitle text up to 4 MiB.');
        }
        $vtt = $format === 'webvtt';
        $text = str_replace(["\r\n", "\r"], "\n", $contents);
        if (str_starts_with($text, "\xef\xbb\xbf")) $text = substr($text, 3);
        $blocks = preg_split('/\n(?:[ \t]*\n)+/', trim($text, "\n"), 50003);
        if (!$blocks || count($blocks) >= 50003) throw new \UnexpectedValueException('Invalid subtitle block count.');
        if ($vtt) {
            $header = array_shift($blocks);
            if (!preg_match('/^WEBVTT(?:[ \t][^\n]*)?$/D', $header) || str_contains($header, '-->') || str_contains($header, 'X-TIMESTAMP-MAP')) {
                throw new \UnexpectedValueException('Expected standalone WebVTT without timestamp maps.');
            }
        }
        $warnings = [];
        $body = "WEBVTT\n\n";
        $cueCount = $dropped = $clipped = 0;
        $previous = PHP_INT_MIN;
        foreach ($blocks as $block) {
            if ($vtt && preg_match('/^NOTE(?:[ \t\n]|$)/', $block) && !str_contains($block, '-->')) continue;
            if ($vtt && preg_match('/^(STYLE|REGION)[ \t]*\n/', $block) && !str_contains($block, '-->')) {
                $warnings['style_removed'] = true;
                continue;
            }
            if ($cueCount + $dropped >= 50000) throw new \UnexpectedValueException('Too many subtitle cues.');
            $lines = explode("\n", $block, 3);
            if (!str_contains($lines[0], '-->')) {
                if ((!$vtt && !preg_match('/^\d+$/D', trim($lines[0]))) || str_starts_with($lines[0], 'X-TIMESTAMP-MAP')) {
                    throw new \UnexpectedValueException('Invalid subtitle identifier.');
                }
                array_shift($lines);
            }
            $timing = array_shift($lines);
            if (!preg_match('/^([^ \t]+)[ \t]+-->[ \t]+([^ \t]+)(?:[ \t]+(.+))?$/D', trim($timing ?? ''), $match)) {
                throw new \UnexpectedValueException('Invalid subtitle timing.');
            }
            $start = self::milliseconds($match[1], $vtt) + $offsetMs;
            $end = self::milliseconds($match[2], $vtt) + $offsetMs;
            if ($start < $previous || $end <= $start) throw new \UnexpectedValueException('Invalid subtitle time order.');
            $previous = $start;
            if (isset($match[3])) $warnings['position_removed'] = true;
            $payload = implode("\n", $lines);
            if (str_contains($payload, '-->')) throw new \UnexpectedValueException('Unexpected timing in cue text.');
            $payload = preg_replace('~<br[ \t]*/?>~i', "\n", $payload);
            $payload = preg_replace([
                '~</?(?:b|i|u|s|c|ruby|rt)(?:\.[^<>\s]+)?>~i',
                '~</?(?:font|v|lang)(?:[. \t][^<>\n]*)?>~i',
                '~<\d[\d:.]*:[\d:.]+>|\{\\\\[^{}\n]*\}~',
            ], '', $payload, -1, $removed);
            if ($removed) $warnings['style_removed'] = true;
            $payload = trim($payload);
            if ($payload === '' || preg_match('/\n[ \t]*\n/', $payload)) throw new \UnexpectedValueException('Invalid subtitle payload.');
            if ($end <= 0 || $start >= $durationMs) {
                ++$dropped;
                continue;
            }
            if ($start < 0 || $end > $durationMs) ++$clipped;
            // Decode text entities once, then escape markup for the WebVTT cue tokenizer.
            $payload = strtr(strtr($payload, ['&amp;' => '&', '&lt;' => '<', '&gt;' => '>', '&nbsp;' => "\u{a0}",
                '&lrm;' => "\u{200e}", '&rlm;' => "\u{200f}"]), ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
            $body .= self::timestamp(max(0, $start)).' --> '.self::timestamp(min($durationMs, $end))."\n$payload\n\n";
            ++$cueCount;
        }
        if (!$cueCount) throw new \UnexpectedValueException('No subtitles on the video timeline.');
        if ($dropped) $warnings['cues_dropped'] = true;
        if ($clipped) $warnings['cues_clipped'] = true;
        $track = compact('id', 'language', 'label', 'forced', 'sdh', 'cueCount');
        return ['track' => $track, 'webvtt' => $body, 'warnings' => array_keys($warnings), 'dropped' => $dropped, 'clipped' => $clipped];
    }

    private static function milliseconds(string $value, bool $vtt): int
    {
        $pattern = $vtt ? '/^(?:(\d{2,6}):)?([0-5]\d):([0-5]\d)\.(\d{3})$/D'
            : '/^(\d{2,6}):([0-5]\d):([0-5]\d),(\d{3})$/D';
        if (!preg_match($pattern, $value, $m)) throw new \UnexpectedValueException('Malformed subtitle timestamp.');
        return (((int) $m[1] * 60 + (int) $m[2]) * 60 + (int) $m[3]) * 1000 + (int) $m[4];
    }

    private static function timestamp(int $ms): string
    {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
