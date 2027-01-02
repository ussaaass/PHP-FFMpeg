<?php
declare(strict_types=1);

namespace FFMpeg\AudioFingerprint;

final class Fingerprint implements \JsonSerializable
{
    public const PROFILE = 'f27/1:fpcalc-1.6.2:algorithm-2:mono-s16le-11025';
    public const RATE = 11025;
    public const STEP = 1365;
    public const DELAY = 28666;
    public const MAX_SECONDS = 14400;

    private function __construct(private array $data) {}

    public static function fromJson(string $json): self
    {
        if (PHP_INT_SIZE < 8) throw new \RuntimeException('64-bit PHP required');
        if (strlen($json) > 32768) throw new \InvalidArgumentException('budget');
        $d = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
        if (($d['profile'] ?? null) !== self::PROFILE || !is_array($d['items'] ?? null)
            || !is_string($d['tools'] ?? null) || !preg_match('/^[a-f0-9]{128}$/D', $d['tools'])
            || !is_bool($d['window'] ?? null)) throw new \InvalidArgumentException('incompatible fingerprint');
        $extended = array_key_exists('timeline', $d);
        $max = ($extended ? self::MAX_SECONDS : 300)*self::RATE;
        foreach (['track','stream','start','end','declared','originUs'] as $key) {
            $bound = in_array($key, ['start','end','declared'], true) ? $max : 3600000;
            if (!is_int($d[$key] ?? null) || $d[$key] < 0 || $d[$key] > $bound) throw new \InvalidArgumentException($key);
        }
        $size = $d['end'] - $d['start'];
        if ($size < 10*self::RATE || $size > 300*self::RATE
            || $d['end'] > $d['declared']+1103 || $d['originUs'] > 100000
            || (!$d['window'] && ($d['start'] || abs($size-$d['declared']) > 1103))
            || count($d['items']) !== intdiv($size-self::DELAY, self::STEP)) {
            throw new \InvalidArgumentException('incomplete audio');
        }
        if ($extended) self::validateWindow($d, $size);
        $index = 0;
        foreach ($d['items'] as $key=>$word) {
            if ($key !== $index++ || !is_int($word) || $word < 0 || $word > 4294967295) throw new \InvalidArgumentException('item');
        }
        return new self($d);
    }

    private static function validateWindow(array $d, int $size): void
    {
        $t = $d['timeline'];
        $rate = $t['sourceRate'] ?? null;
        $pipe = $t['pipe'] ?? null;
        $start = $d['start']; $end = $d['end'];
        if (!$d['window'] || $d['originUs'] !== 0 || ($t['version'] ?? null) !== 1
            || $start % self::RATE || $end % self::RATE || $end > $d['declared']
            || !is_int($rate) || $rate < 8000 || $rate > 96000
            || !is_int($t['durationTicks'] ?? null) || $t['durationTicks'] > self::MAX_SECONDS*$rate
            || $t['durationTicks'] < intdiv($end,self::RATE)*$rate
            || (int)round($t['durationTicks']*self::RATE/$rate) !== $d['declared']
            || !is_int($t['containerUs'] ?? null) || $t['containerUs'] > self::MAX_SECONDS*1000000
            || $t['containerUs'] < intdiv($end,self::RATE)*1000000
            || ($t['samples'] ?? null) !== $size || ($t['requested'] ?? null) !== [$start,$end]
            || ($t['unanalysed'] ?? null) !== [[0,$start],[$end,$d['declared']]]
            || !is_array($pipe) || count($pipe) !== 2 || !is_int($pipe[0] ?? null) || !is_int($pipe[1] ?? null)
            || $pipe[0] < max(0,$start-3*self::RATE) || $pipe[0] > $start || $pipe[1] < $end || $pipe[1] > $end+self::RATE
            || !is_string($t['pcmSha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $t['pcmSha256'])) {
            throw new \InvalidArgumentException('window timeline');
        }
    }

    public function jsonSerialize(): array { return $this->data; }
}
