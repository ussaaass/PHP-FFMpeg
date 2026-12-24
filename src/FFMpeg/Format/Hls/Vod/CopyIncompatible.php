<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** @internal Only explicit compatibility failures allow a pre-delivery encoding fallback. */
final class CopyIncompatible extends \UnexpectedValueException
{
    public function __construct(public string $track, string $message, public string $reason = 'incompatible')
    {
        parent::__construct($message);
    }
}
