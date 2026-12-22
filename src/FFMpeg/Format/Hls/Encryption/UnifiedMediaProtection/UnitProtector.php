<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection;

final class UnitProtector
{
    public const PROFILE = 'phpffmpeg-ump-experimental-aes256ctr-hmac256';
    private const DOMAIN = "phpffmpeg-ump-unit\0";

    public function __construct(private bool $allowExplicitNonce = false) {}

    /** @return array{ciphertext:string,nonce:string,tag:string} */
    public function protect(string $clear, UnitContext $context, KeyMaterial $key, ?string $nonce = null): array
    {
        if ($clear === '' || strlen($clear) !== $context->jsonSerialize()['length']) {
            throw new \InvalidArgumentException('Unit bytes do not match the trusted context length.');
        }
        if ($nonce !== null && !$this->allowExplicitNonce) {
            throw new \InvalidArgumentException('Explicit UMP nonces are restricted to test vectors.');
        }
        $nonce ??= random_bytes(16);
        if (strlen($nonce) !== 16) throw new \InvalidArgumentException('UMP unit nonce must contain 16 bytes.');
        $aesKey = $this->derive($key, 'aes-256-ctr', $context);
        $ciphertext = openssl_encrypt($clear, 'aes-256-ctr', $aesKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $nonce);
        if (!is_string($ciphertext) || strlen($ciphertext) !== strlen($clear)) throw new \RuntimeException('UMP AES-CTR encryption failed.');
        return ['ciphertext' => $ciphertext, 'nonce' => $nonce, 'tag' => $this->tag($context, $key, $nonce, $ciphertext)];
    }

    public function reveal(string $ciphertext, UnitContext $context, KeyMaterial $key, string $nonce, string $tag): string
    {
        if (strlen($ciphertext) !== $context->jsonSerialize()['length'] || strlen($nonce) !== 16 || strlen($tag) !== 32) {
            throw new \UnexpectedValueException('UMP unit boundary mismatch.');
        }
        $expected = $this->tag($context, $key, $nonce, $ciphertext);
        if (!hash_equals($expected, $tag)) throw new \UnexpectedValueException('UMP unit authentication failed.');
        $clear = openssl_decrypt($ciphertext, 'aes-256-ctr', $this->derive($key, 'aes-256-ctr', $context), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $nonce);
        if (!is_string($clear) || strlen($clear) !== strlen($ciphertext)) throw new \RuntimeException('UMP AES-CTR decryption failed.');
        return $clear;
    }

    private function tag(UnitContext $context, KeyMaterial $key, string $nonce, string $ciphertext): string
    {
        $mac = hash_init('sha256', HASH_HMAC, $this->derive($key, 'hmac-sha256', $context));
        hash_update($mac, self::DOMAIN.$this->binding($context).$nonce);
        hash_update($mac, $ciphertext);
        return hash_final($mac, true);
    }

    private function derive(KeyMaterial $key, string $purpose, UnitContext $context): string
    {
        return hash_hkdf('sha256', $key->bytes(), 32, self::PROFILE."\0".$purpose."\0".$this->binding($context), str_repeat("\0", 16));
    }

    private function binding(UnitContext $context): string
    {
        return json_encode($context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
