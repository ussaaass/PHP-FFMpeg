<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Optional transport with stable historical reads or equivalent immutable-object guarantees. */
interface RangeObjectStorage extends ObjectStorage
{
    /** Stream a single checked 206, using the exact snapshot. Consumer exceptions must propagate unchanged. */
    public function readRange(ObjectTarget $target, ObjectReceipt $expected, ObjectRange $range, \Closure $consume): void;
}
