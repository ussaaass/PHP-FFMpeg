<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** The producer guarantees atomic completion and immutable local files until acceptance. */
final class ClosedUnit
{
    public function __construct(private string $path, private int $length)
    {
        if ($length < 1 || !stream_is_local($path) || str_contains($path, '://')) {
            throw new \InvalidArgumentException('Expected a closed local file and a positive byte count.');
        }
    }

    public function length(): int { return $this->length; }

    /** @internal */
    public function read(): string
    {
        if (!is_file($this->path)) {
            throw new \UnexpectedValueException('Missing closed unit.');
        }
        $data = @file_get_contents($this->path, false, null, 0, $this->length + 1);
        if ($data === false || strlen($data) !== $this->length) {
            throw new \UnexpectedValueException('Unit size mismatch.');
        }

        return $data;
    }
}
