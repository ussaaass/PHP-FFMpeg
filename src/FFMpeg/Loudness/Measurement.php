<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

final class Measurement implements \JsonSerializable
{
    private function __construct(private array $values) {}

    public function integratedLufs(): ?float { return $this->values['integrated'] ?? $this->values['input_i']; }

    /** @internal Public reading; raw pass statistics remain available under their original keys. */
    public function withReference(array $reference): self
    {
        return new self($this->values + ['integrated'=>$reference['integrated'],'measurementMethod'=>$reference['method']]);
    }
    public function truePeakDbtp(): ?float { return $this->values['input_tp']; }
    public function rangeLu(): float { return $this->values['input_lra']; }
    public function mode(): string { return $this->values['normalization_type']; }
    public function jsonSerialize(): array { return $this->values; }

    /** @internal Only accept the named filter's flat, string-valued schema. */
    public static function parse(string $diagnostics, int $index): self
    {
        $error = new \UnexpectedValueException('Invalid loudness statistics.');
        $prefix = '/^\[loudnorm@t'.$index.' @ (?:0x)?[a-fA-F0-9]+\]\s*/m';
        if (strlen($diagnostics) > 1048576 || preg_match_all($prefix, $diagnostics, $hits, PREG_OFFSET_CAPTURE) !== 1) throw $error;
        [$header,$position] = $hits[0][0];
        $block = substr($diagnostics, $position + strlen($header), 4096);
        if (!preg_match('/^\{[^{}]*\}(?=\h*(?:\R|$))/', $block, $match)) throw $error;
        $json = $match[0];
        $data = json_decode($json, true, 3, JSON_THROW_ON_ERROR);
        if (!is_array($data) || count($data) !== 10 || substr_count($json, ':') !== 10 || str_contains($json, '\\')
            || !in_array($data['normalization_type'] ?? '', ['linear','dynamic'], true)) throw $error;
        foreach (['input_i'=>[-99,99], 'input_tp'=>[-999,99], 'input_lra'=>[0,99], 'input_thresh'=>[-99,0],
            'output_i'=>[-99,10], 'output_tp'=>[-999,99], 'output_lra'=>[0,99], 'output_thresh'=>[-99,0],
            'target_offset'=>[-99,99]] as $key => [$min,$max]) {
            $v = $data[$key] ?? null;
            if (!is_string($v)) throw $error;
            if (($v === '-inf' && in_array($key, ['input_i','input_tp','output_i','output_tp'], true))
                || ($key === 'target_offset' && in_array($v, ['inf','+inf'], true))) {
                $data[$key] = null;
                continue;
            }
            // A single binary64 subnormal can report -6466.12 dBTP with no gated I.
            $tiny = $data['input_i'] === null && ($key === 'input_tp' || $key === 'output_tp');
            $number = $tiny ? '/^-?\d{1,4}(?:\.\d{1,2})?$/D' : '/^-?\d{1,3}(?:\.\d{1,2})?$/D';
            if (!preg_match($number, $v) || (float)$v < ($tiny ? -6466.12 : $min) || (float)$v > $max) throw $error;
            $data[$key] = (float)$v;
        }
        if ($data['input_i'] !== null && (in_array(null, $data, true) || $data['input_tp'] < -99)) throw $error;

        return new self($data);
    }
}
