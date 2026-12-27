<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

/** @internal F17 one-second CFR windows. No alternate metric or synthetic alignment. */
final class QualityEvidence
{
    public static function check(bool $ok): void
    {
        if (!$ok) throw new \UnexpectedValueException('Invalid F21 evidence.');
    }

    public static function number(mixed $n, float $low, float $high): bool
    {
        return (is_float($n) || is_int($n)) && is_finite($n) && $n >= $low && $n <= $high;
    }

    public static function verify(array $q, array $p, string $version): array
    {
        $f = $q['format'];
        self::check($q['ffmpeg'] === $version && $q['scaling'] === 'none' && $q['startUs'] === 0
            && $q['durationUs'] === $p['seconds'] * 1000000 && $q['frames'] === $p['fps'] * $p['seconds']
            && $q['segmentMs'] === 1000 && in_array($q['alignment'], ['neighbor_check', 'inconclusive'], true)
            && $f['width'] === intdiv($p['height'] * 16, 9) && $f['height'] === $p['height'] && $f['pixelFormat'] === 'yuv420p'
            && $f['color_range'] === 'tv' && $f['color_space'] === 'bt709'
            && in_array($f['color_transfer'], ['unknown', 'bt709'], true) && in_array($f['color_primaries'], ['unknown', 'bt709'], true));
        $v = $q['vmaf'];
        $measured = $v['status'] === 'measured';
        self::check($v['model'] === 'vmaf_v0.6.1' && ($measured ? $v['reason'] === null
            : $v['status'] === 'skipped' && in_array($v['reason'], ['model_missing', 'filter_missing'], true)));
        $names = $measured ? ['ssim', 'psnrDb', 'vmaf'] : ['ssim', 'psnrDb'];
        self::check(count($q['segments']) === $p['seconds'] && count($q['overall']) === count($names)
            && count($q['segmentP05']) === count($names));
        $means = $pooled = [];
        foreach ($q['segments'] as $i => $segment) {
            self::check(is_int($i) && $i === count($means['ssim'] ?? []) && $segment['startUs'] === $i * 1000000
                && $segment['endUs'] === ($i + 1) * 1000000 && $segment['frames'] === $p['fps'] && count($segment['metrics']) === count($names));
            foreach ($names as $name) {
                $mean = self::metric($name, $segment['metrics'][$name]);
                $means[$name][] = $mean;
                $pooled[$name][] = $name === 'psnrDb' ? 10 ** (-$mean / 10) : $mean;
            }
        }
        $scores = [];
        foreach ($names as $name) {
            $mean = self::metric($name, $q['overall'][$name]);
            $expected = array_sum($pooled[$name]) / $p['seconds'];
            if ($name === 'psnrDb') $expected = $expected == 0 ? INF : -10 * log10($expected);
            sort($means[$name], SORT_NUMERIC);
            $tail = $means[$name][intdiv($p['seconds'] - 1, 20)];
            self::check(($mean === $expected || abs($mean - $expected) <= 1e-8)
                && $q['segmentP05'][$name] === ($tail === INF ? 'inf' : $tail));
            if ($p['seconds'] === 1) self::check($q['overall'][$name] === $q['segments'][0]['metrics'][$name]);
            $scores[$name] = $q['overall'][$name]['mean'];
        }
        return $scores + ['vmaf' => null];
    }

    private static function metric(string $name, array $stats): float
    {
        self::check(count($stats) === 2);
        foreach (['mean', 'p05'] as $key) {
            $value = $stats[$key];
            if ($name === 'psnrDb' && $value === 'inf') continue;
            self::check(match ($name) {
                'ssim' => self::number($value, -1, 1), 'psnrDb' => self::number($value, 0, 200),
                'vmaf' => self::number($value, 0, 100),
            });
        }
        self::check($stats['mean'] !== 'inf' || $stats['p05'] === 'inf');
        return $stats['mean'] === 'inf' ? INF : (float) $stats['mean'];
    }

    public static function matchTarget(array $p, array $metrics): ?string
    {
        if ($p['mode'] === 'rate' && abs($metrics['payloadBps'] - $p['bitrate']) > $p['bitrate'] * 0.05) return 'rate_unmatched';
        if ($p['mode'] === 'quality') {
            $value = $metrics[$p['metric']];
            if ($value === null) return 'metric_unavailable';
            if ($value === 'inf' || abs($value - $p['target']) > $p['tolerance'] + 1e-10) return 'quality_unmatched';
        }
        return null;
    }
}
