<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

final class LoudnessPolicy implements \JsonSerializable
{
    public const AUTO = 'auto', LINEAR_ONLY = 'linear_only', DYNAMIC = 'dynamic';

    private function __construct(private array $settings) {}

    // Validate even for callers using weak scalar coercion.
    public static function create(mixed $integrated = -16, mixed $truePeak = -1.5, mixed $range = 11,
        mixed $tolerance = 0.5, mixed $maxGain = 24, mixed $mode = self::AUTO, mixed $dualMono = false,
        mixed $sampleRate = null, mixed $encoder = null, mixed $kbps = null): self
    {
        $settings = get_defined_vars();
        foreach (['integrated' => [-70,-5], 'truePeak' => [-9,0], 'range' => [1,50],
            'tolerance' => [0,2], 'maxGain' => [0,60]] as $key => [$min,$max]) {
            $v = $settings[$key];
            if ((!is_float($v) && !is_int($v)) || !is_finite($v) || $v < $min || $v > $max || round($v, 2) != $v) {
                throw new \InvalidArgumentException("Invalid loudness $key.");
            }
        }
        if ($integrated >= $truePeak || !is_bool($dualMono) || !in_array($mode, [self::AUTO,self::LINEAR_ONLY,self::DYNAMIC], true)
            || !in_array($sampleRate, [null,8000,12000,16000,22050,24000,32000,44100,48000,88200,96000,192000], true)
            || !in_array($encoder, [null,'aac','libopus','libvorbis','libmp3lame','flac','pcm_s16le','pcm_s24le'], true)
            || ($kbps !== null && (!is_int($kbps) || $kbps < 16 || $kbps > 640))) {
            throw new \InvalidArgumentException('Invalid loudness configuration.');
        }

        return new self($settings);
    }

    public function jsonSerialize(): array { return $this->settings; }

    /** @internal */
    public function filter(int $index, ?Measurement $first = null): string
    {
        $s = $this->settings;
        $args = ['I'=>$s['integrated'], 'TP'=>$s['truePeak'], 'LRA'=>$s['range']];
        if ($first !== null) {
            $m = $first->jsonSerialize();
            if ($m['input_i'] === null || $m['input_tp'] === null || $m['target_offset'] === null) {
                throw new \LogicException('Incomplete loudness measurement.');
            }
            $args += ['measured_I'=>$m['input_i'], 'measured_TP'=>$m['input_tp'], 'measured_LRA'=>$m['input_lra'],
                'measured_thresh'=>$m['input_thresh'], 'offset'=>$m['target_offset']];
        }
        $parts = [];
        foreach ($args as $name => $value) $parts[] = $name.'='.number_format($value, 2, '.', '');
        $parts[] = 'dual_mono='.($s['dualMono'] ? 'true' : 'false');
        $parts[] = 'linear='.($first && $s['mode'] !== self::DYNAMIC ? 'true' : 'false');

        return 'loudnorm@t'.$index.'='.implode(':', $parts).':print_format=json';
    }
}
