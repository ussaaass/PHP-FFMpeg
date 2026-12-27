<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** Trusted transport. Commit methods MUST atomically reject an existing current object. */
interface ObjectStorage
{
    /** Stable, credential-free identity including service, routing and tenant scope. */
    public function identity(): string;

    public function initiate(ObjectTarget $target, string $marker): string;

    /** @param resource $body Seekable exact part, positioned at zero; caller owns it. */
    public function uploadPart(ObjectTarget $target, string $uploadId, int $number, $body, int $bytes, string $sha256): string;

    public function listParts(ObjectTarget $target, string $uploadId, ?int $after): PartPage;

    /** @param list<StoredPart> $parts Ascending, exact completion list. */
    public function complete(ObjectTarget $target, string $uploadId, array $parts): void;

    /** @param resource $body Seekable exact object, positioned at zero; caller owns it. */
    public function put(ObjectTarget $target, $body, int $bytes, string $sha256, string $marker): void;

    /** Return null only for a definitive missing current object. */
    public function head(ObjectTarget $target): ?ObjectReceipt;

    /** Stream one full snapshot from byte zero against the supplied receipt, delivering chunks to $consume. */
    public function read(ObjectTarget $target, ObjectReceipt $expected, \Closure $consume): ObjectReceipt;
}
