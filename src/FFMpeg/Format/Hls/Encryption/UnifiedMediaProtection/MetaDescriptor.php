<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection;

final class MetaDescriptor
{
    public const MAGIC = "PFFUMP1\n";
    public const VERSION = 1;
    public const MAX_BYTES = 4194304;

    public function __construct(private bool $allowExplicitNonce = false) {}

    /** @param array<string,mixed> $mapping @param array<string,mixed> $custom */
    public function seal(string $releaseId, array $mapping, array $custom, KeyMaterial $key, ?string $nonce = null): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $releaseId)) throw new \InvalidArgumentException('Invalid UMP release ID.');
        $custom = CompactMapping::legacyCustom($custom);
        if ($nonce !== null && !$this->allowExplicitNonce) throw new \InvalidArgumentException('Explicit UMP nonces are restricted to test vectors.');
        $payload = json_encode(['profile' => UnitProtector::PROFILE, 'version' => $releaseId, 'mapping' => $mapping, 'custom' => (object) $custom],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $this->wrap($payload, $releaseId, $key, self::VERSION, $nonce ?? random_bytes(12));
    }

    public function sealCompact(string $releaseId, array $mapping, array $custom, KeyMaterial $key): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $releaseId)) throw new \InvalidArgumentException('Invalid UMP release ID.');
        return $this->wrap(CompactMapping::encode($releaseId, $mapping, $custom), $releaseId, $key, 2, random_bytes(12));
    }

    private function wrap(string $payload, string $releaseId, KeyMaterial $key, int $revision, string $nonce): string
    {
        if (strlen($nonce) !== 12) throw new \InvalidArgumentException('UMP metadata nonce must contain 12 bytes.');
        if (strlen($payload) > self::MAX_BYTES - 41) throw new \LengthException('UMP descriptor budget exceeded.');
        $aad = self::MAGIC.chr($revision).$releaseId;
        $tag = '';
        $ciphertext = openssl_encrypt($payload, 'aes-256-gcm', $this->derive($key, $releaseId), OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
        if (!is_string($ciphertext) || strlen($tag) !== 16) throw new \RuntimeException('UMP metadata encryption failed.');
        return self::MAGIC.chr($revision).pack('V', strlen($ciphertext)).$nonce.$tag.$ciphertext;
    }

    /** @return array{profile:string,version:string,mapping:array,custom:array} */
    public function open(string $bytes, string $releaseId, KeyMaterial $key): array
    {
        if (strlen($bytes) < 8 + 1 + 4 + 12 + 16 || strlen($bytes) > self::MAX_BYTES) throw new \UnexpectedValueException('Invalid UMP metadata size.');
        if (substr($bytes, 0, 8) !== self::MAGIC || ord($bytes[8]) !== self::VERSION) throw new \UnexpectedValueException('Unknown UMP metadata profile.');
        $aad = self::MAGIC.$bytes[8].$releaseId;
        $length = unpack('V', substr($bytes, 9, 4))[1];
        if ($length < 1 || $length !== strlen($bytes) - 41) throw new \UnexpectedValueException('UMP metadata length mismatch.');
        $nonce = substr($bytes, 13, 12); $tag = substr($bytes, 25, 16); $ciphertext = substr($bytes, 41);
        $payload = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->derive($key, $releaseId), OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        if (!is_string($payload)) throw new \UnexpectedValueException('UMP metadata authentication failed.');
        $decoded = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || ($decoded['profile'] ?? null) !== UnitProtector::PROFILE || ($decoded['version'] ?? null) !== $releaseId
            || !is_array($decoded['mapping'] ?? null) || !is_array($decoded['custom'] ?? null)) throw new \UnexpectedValueException('Invalid UMP metadata payload.');
        try {
            $decoded['custom'] = CompactMapping::legacyCustom($decoded['custom']);
        } catch (\Throwable $error) {
            throw new \UnexpectedValueException('Invalid UMP custom data.', 0, $error);
        }
        return $decoded;
    }

    private function derive(KeyMaterial $key, string $releaseId): string
    {
        return hash_hkdf('sha256', $key->bytes(), 32, "phpffmpeg-ump-meta\0aes-256-gcm\0".$releaseId, str_repeat("\0", 16));
    }
}
