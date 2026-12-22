<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** One sink per release. Object IDs include the version. No sink may reenter its session. */
interface DeliverySink
{
    /** Reserve one whole input unit or refuse it without consuming anything. */
    public function ready(string $objectId, int $length): bool;
    public function begin(string $objectId): void;
    public function write(string $objectId, int $offset, string $bytes): void;
    public function seal(string $objectId): void;

    /** Drain and return cumulative receipts. A protected session then submits its descriptor and drains again.
     * @return array<string,array{lengthBytes:int,sha256:string}>
     */
    public function receipts(): array;
    public function abort(): void;
}
