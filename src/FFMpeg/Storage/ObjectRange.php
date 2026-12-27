<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Exact zero-based offset and positive length. */
final class ObjectRange
{
    private int $offset;
    private int $length;

    public function __construct(mixed $offset, mixed $length)
    {
        if (!is_int($offset) || !is_int($length) || $offset < 0 || $length <= 0 || $offset > PHP_INT_MAX - $length) {
            throw new \InvalidArgumentException('Invalid object range.');
        }
        $this->offset = $offset;
        $this->length = $length;
    }

    public function offset(): int { return $this->offset; }
    public function length(): int { return $this->length; }
    public function end(): int { return $this->offset + $this->length - 1; }
    public function header(): string { return 'bytes='.$this->offset.'-'.$this->end(); }
}
