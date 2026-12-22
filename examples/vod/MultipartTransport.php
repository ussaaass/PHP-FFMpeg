<?php

declare(strict_types=1);

namespace PHPFFMpegExamples\Vod;

/** One private staging prefix per release. Transport owns upload IDs and remote cleanup. */
interface MultipartTransport
{
    public function begin(string $objectId): void;

    /** Start an upload, returning a waiter that throws on failure. Parts start at one. */
    public function submit(string $objectId, int $part, string $bytes): \Closure;

    /** Complete in part order and verify the stored bytes. @return array{lengthBytes:int,sha256:string} */
    public function complete(string $objectId): array;

    /** Settle outstanding work, cancel open uploads and discard completed staging objects. */
    public function abort(): void;
}
