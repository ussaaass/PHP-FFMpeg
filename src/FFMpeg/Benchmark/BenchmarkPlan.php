<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

/** One sample per comparison. Only the immutable, path-free snapshot enters reports. */
final class BenchmarkPlan
{
    public const CODECS = ['libx264' => 'h264', 'libx265' => 'hevc', 'h264_videotoolbox' => 'h264', 'hevc_videotoolbox' => 'hevc'];
    private const DEFAULTS = [
        'sample' => 'motion', 'height' => 720, 'fps' => 25, 'seconds' => 2,
        'encoders' => ['libx264'], 'presets' => [], 'threads' => 1, 'concurrency' => [1, 2],
        'warmup' => 1, 'repeat' => 3, 'timeout' => 120, 'deadline' => 900,
        'cpuSlots' => 8, 'sessions' => 1, 'memoryMiB' => 4096, 'diskMiB' => 4096,
        'mode' => 'fixed', 'bitrate' => 2500000, 'rates' => [], 'metric' => 'ssim',
        'target' => null, 'tolerance' => null, 'quality' => true,
    ];
    private array $options;
    private ?string $file;

    public function __construct(array $options = [])
    {
        $source = $options['source'] ?? null;
        $this->file = null;
        if (array_key_exists('source', $options)) {
            if (isset($options['sample']) || !is_string($source) || str_contains($source, "\0")
                || str_contains($source, '://') || !stream_is_local($source) || !is_file($source) || !is_readable($source) || !realpath($source)) {
                throw new \InvalidArgumentException('Expected a readable local file.');
            }
            $this->file = realpath($source);
            unset($options['source']);
            $options['sample'] = 'local';
        } elseif (($options['sample'] ?? '') === 'local') {
            throw new \InvalidArgumentException('Missing local input.');
        }
        $this->options = self::validate($options);
    }

    public function options(): array { return $this->options; }
    public function source(): ?string { return $this->file; }

    /** Also used for path-free replay. All multipliers are bounded before expansion. */
    public static function validate(array $options): array
    {
        $p = array_replace(self::DEFAULTS, $options);
        self::require(PHP_INT_SIZE === 8 && !array_diff_key($options, self::DEFAULTS));
        foreach (['threads' => [1, 16], 'warmup' => [0, 2], 'repeat' => [1, 10], 'seconds' => [1, 60],
            'timeout' => [1, 600], 'deadline' => [1, 3600], 'cpuSlots' => [1, 128], 'sessions' => [0, 4],
            'memoryMiB' => [1, 65536], 'diskMiB' => [1, 16384], 'bitrate' => [100000, 100000000]] as $key => [$min, $max]) {
            self::require(is_int($p[$key]) && $p[$key] >= $min && $p[$key] <= $max);
        }
        foreach (['sample' => ['still', 'motion', 'fast', 'texture', 'local'], 'height' => [720, 1080, 2160],
            'fps' => [25, 30], 'mode' => ['fixed', 'rate', 'quality'], 'metric' => ['ssim', 'psnrDb', 'vmaf']] as $key => $allowed) {
            self::require(in_array($p[$key], $allowed, true));
        }
        foreach (['encoders' => 4, 'concurrency' => 3, 'rates' => 6] as $key => $limit) {
            $list = $p[$key];
            self::require(is_array($list) && count($list) <= $limit && ($list || $key === 'rates'));
            $seen = [];
            foreach ($list as $index => $item) {
                self::require($index === count($seen) && !in_array($item, $seen, true) && match ($key) {
                    'encoders' => is_string($item) && isset(self::CODECS[$item]),
                    'concurrency' => in_array($item, [1, 2, 4], true),
                    'rates' => is_int($item) && $item >= 100000 && $item <= 100000000,
                });
                $seen[] = $item;
            }
        }
        self::require(($p['mode'] === 'quality' || $p['metric'] === 'ssim') && is_bool($p['quality']) && is_array($p['presets']) && !array_diff_key($p['presets'], array_flip($p['encoders'])));
        foreach ($p['encoders'] as $encoder) {
            if (self::hardware($encoder)) {
                self::require(!array_key_exists($encoder, $p['presets']));
            } else {
                $p['presets'] += [$encoder => 'fast'];
                self::require(in_array($p['presets'][$encoder], ['ultrafast', 'veryfast', 'fast', 'medium', 'slow'], true));
            }
        }
        self::require(($p['mode'] === 'fixed') === !$p['rates']);
        if ($p['mode'] === 'quality') {
            $max = ['ssim' => 1, 'psnrDb' => 150, 'vmaf' => 100][$p['metric']];
            foreach (['target', 'tolerance'] as $key) {
                $n = $p[$key];
                self::require((is_int($n) || is_float($n)) && is_finite($n) && $n > 0 && $n <= $max);
            }
            self::require($p['quality'] && $p['tolerance'] < $p['target']);
        } else {
            self::require($p['target'] === null && $p['tolerance'] === null);
        }
        self::require(self::jobs($p) <= 320);
        return $p;
    }

    public static function hardware(string $encoder): bool { return str_ends_with($encoder, '_videotoolbox'); }

    public static function jobs(array $p): int
    {
        return count($p['encoders']) * (count($p['rates']) + array_sum($p['concurrency']) * ($p['warmup'] + $p['repeat']));
    }

    private static function require(bool $valid): void
    {
        if (!$valid) throw new \InvalidArgumentException('Invalid F21 benchmark option or combination.');
    }
}
