<?php
declare(strict_types=1);

namespace FFMpeg\Color;

/** @internal Restricted to the packet/frame projections used by Probe. */
final class CompactRows
{
    private string $pending = '';
    private array $required;
    private array $optional;
    private \Closure $consume;
    private bool $afterSide = false;

    public function __construct(string $entries, callable $consume)
    {
        [$main, $side] = explode(':', $entries);
        $this->required = explode(',', explode('=', $main)[1]);
        $this->optional = explode(',', explode('=', $side)[1]);
        $this->consume = \Closure::fromCallable($consume);
    }

    public function push(string $chunk): void
    {
        $lines = explode("\n", $this->pending.$chunk);
        $this->pending = array_pop($lines);
        if (strlen($this->pending) > 8192) throw new \RuntimeException('pressure');
        foreach ($lines as $line) {
            if (strlen($line) > 8192) throw new \RuntimeException('pressure');
            // Older compact writers terminate a side-data section with a second newline.
            if ($line === '' && $this->afterSide) {
                $this->afterSide = false;
                continue;
            }
            $row = ['side'=>[]];
            foreach (explode('|', $line) as $part) {
                if (!preg_match('~^(?:(side_datum/[a-z0-9_]+):)?([a-z_]+)=([^=]+)$~D', $part, $m)) {
                    throw new \RuntimeException('record');
                }
                [, $prefix, $key, $value] = $m;
                $side = in_array($key, $this->optional, true);
                if (!$side && ($prefix !== '' || !in_array($key, $this->required, true))) throw new \RuntimeException('record');
                if ($prefix !== '') {
                    $type = $key === 'side_data_type' ? $value : end($row['side']);
                    $expected = match ($type) {
                        'Mastering display metadata' => 'mastering_display_metadata',
                        'Content light level metadata' => 'content_light_level_metadata',
                        'Skip Samples' => 'skip_samples',
                        'H.26[45] User Data Unregistered SEI message' => 'h_26_45__user_data_unregistered_sei_message',
                        default => null,
                    };
                    if ($expected !== null && $prefix !== 'side_datum/'.$expected) throw new \RuntimeException('record');
                }
                if ($key === 'side_data_type') {
                    if (in_array($value, $row['side'], true)) throw new \RuntimeException('duplicate');
                    $row['side'][] = $value;
                } else {
                    if (isset($row[$key])) throw new \RuntimeException('duplicate');
                    if ($side) {
                        $type = match ($key) {
                            'skip_samples','discard_padding' => 'Skip Samples',
                            'max_content','max_average' => 'Content light level metadata',
                            default => 'Mastering display metadata',
                        };
                        if (end($row['side']) !== $type) throw new \RuntimeException('record');
                    }
                    $row[$key] = $value;
                }
            }
            if (array_diff($this->required, array_keys($row)) || ($row['side'] === ['Skip Samples'] &&
                array_diff($this->optional, ['side_data_type'], array_keys($row)))) throw new \RuntimeException('record.missing');
            if (isset($row['flags']) && !preg_match('/^[K_][D_][C_]$/D', $row['flags'])) throw new \RuntimeException('record');
            $this->afterSide = (bool)$row['side'];
            ($this->consume)($row);
        }
    }

    public function finish(): void
    {
        if ($this->pending !== '') throw new \RuntimeException('truncated');
    }
}
