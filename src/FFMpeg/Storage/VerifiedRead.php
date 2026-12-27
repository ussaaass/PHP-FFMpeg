<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

/** @internal Common full snapshot validation for publication metadata and retained sessions. */
final class VerifiedRead
{
    public static function encode(ObjectReceipt $receipt): array
    {
        return ['bytes' => $receipt->bytes(), 'etag' => $receipt->etag(), 'version' => $receipt->version(),
            'marker' => $receipt->marker()];
    }

    public static function receipt(array $row): ObjectReceipt
    {
        if (array_keys($row) !== ['bytes', 'etag', 'version', 'marker'] || !is_int($row['bytes'])
            || !is_string($row['etag']) || ($row['version'] !== null && !is_string($row['version']))
            || !is_string($row['marker']) || !self::digest($row['marker'])) {
            throw new UploadException('invalid_manifest', 'read');
        }
        return new ObjectReceipt($row['bytes'], $row['etag'], $row['version'], $row['marker']);
    }

    public static function digest(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/\A[a-f0-9]{64}\z/', $value);
    }

    public static function stream(ObjectStorage $storage, ObjectTarget $target, ObjectReceipt $receipt, ?string $digest,
        \Closure $consume, ?TransferControl $control = null): string
    {
        $control?->guard('read');
        $hash = hash_init('sha256');
        $remaining = $receipt->bytes();
        $actual = $storage->read($target, $receipt, static function (string $chunk) use (&$remaining, $hash, $consume, $control): void {
            $control?->guard('read');
            $remaining -= strlen($chunk);
            if ($remaining < 0) throw new UploadException('invalid_response', 'read');
            hash_update($hash, $chunk);
            $consume($chunk);
        });
        $control?->guard('read');
        $digestActual = hash_final($hash);
        if ($remaining !== 0 || !$receipt->matches($actual) || ($digest !== null && $digest !== $digestActual)) {
            throw new UploadException('invalid_content', 'read');
        }
        return $digestActual;
    }

    public static function text(ObjectStorage $storage, ObjectTarget $target, ObjectReceipt $receipt, int $max,
        ?string $digest = null, ?TransferControl $control = null): string
    {
        if ($receipt->bytes() < 1 || $receipt->bytes() > $max) throw new UploadException('budget', 'read');
        $text = '';
        self::stream($storage, $target, $receipt, $digest, static function (string $chunk) use (&$text): void {
            $text .= $chunk;
        }, $control);
        return $text;
    }

    public static function json(string $text): array
    {
        $value = json_decode($text, true, 16);
        if (!is_array($value) || json_encode($value, JSON_UNESCAPED_SLASHES) !== $text) {
            throw new UploadException('invalid_manifest', 'read');
        }
        return $value;
    }
}
