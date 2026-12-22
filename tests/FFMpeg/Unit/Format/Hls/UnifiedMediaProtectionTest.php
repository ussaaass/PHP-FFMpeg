<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Format\Hls;

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\{CompactMapping, KeyMaterial, MetaDescriptor, UnitContext, UnitProtector};
use PHPUnit\Framework\TestCase;

final class UnifiedMediaProtectionTest extends TestCase
{
    public function testSecretDiagnosticsAndSerialization(): void
    {
        $secret = str_repeat('k', 32);
        $key = new KeyMaterial($secret);
        self::assertStringNotContainsString($secret, print_r($key, true));
        self::assertSame('{}', json_encode($key));
        if (PHP_VERSION_ID >= 80200) {
            $parameter = (new \ReflectionMethod(KeyMaterial::class, '__construct'))->getParameters()[0];
            self::assertCount(1, $parameter->getAttributes(\SensitiveParameter::class));
        }
        $this->expectException(\LogicException::class);
        serialize($key);
    }

    private function context(int $length = 32): UnitContext
    {
        return new UnitContext('release-1', 'video', 'media', 65536, 'release-1/video/0.m4s', 1024, $length);
    }

    public function testEqualLengthUnitRoundTripAndBinding(): void
    {
        $key = new KeyMaterial(str_repeat("\x11", 32));
        $clear = str_repeat('A', 32);
        $protector = new UnitProtector(true);
        $protected = $protector->protect($clear, $this->context(), $key, str_repeat("\x22", 16));
        self::assertSame(strlen($clear), strlen($protected['ciphertext']));
        self::assertSame($clear, $protector->reveal($protected['ciphertext'], $this->context(), $key, $protected['nonce'], $protected['tag']));
        $wrong = new UnitContext('release-1', 'audio', 'media', 65536, 'release-1/audio/0.m4s', 1024, 32);
        $this->expectException(\UnexpectedValueException::class);
        $protector->reveal($protected['ciphertext'], $wrong, $key, $protected['nonce'], $protected['tag']);
    }

    public function testMetadataIsAuthenticatedAndContainsCustomValues(): void
    {
        $key = new KeyMaterial(str_repeat("\x11", 32));
        $descriptor = new MetaDescriptor(true);
        $bytes = $descriptor->seal('release-1', ['tracks' => ['video']], ['title' => '中文', 'enabled' => true], $key, str_repeat("\x33", 12));
        self::assertSame(['tracks' => ['video']], $descriptor->open($bytes, 'release-1', $key)['mapping']);
        self::assertSame('中文', $descriptor->open($bytes, 'release-1', $key)['custom']['title']);
        $bytes[45] = chr(ord($bytes[45]) ^ 1);
        $this->expectException(\UnexpectedValueException::class);
        $descriptor->open($bytes, 'release-1', $key);
    }

    public function testRejectsWrongReleaseAndLength(): void
    {
        $key = new KeyMaterial(str_repeat("\x11", 32));
        $protector = new UnitProtector();
        $this->expectException(\InvalidArgumentException::class);
        $protector->protect('short', $this->context(), $key, str_repeat("\x22", 16));
    }

    public function testExplicitNoncesRequireTestMode(): void
    {
        $key = new KeyMaterial(str_repeat("\x11", 32));
        $this->expectException(\InvalidArgumentException::class);
        (new UnitProtector())->protect(str_repeat('A', 32), $this->context(), $key, str_repeat("\x22", 16));
    }

    public function testDescriptorExplicitNonceRequiresTestMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new MetaDescriptor())->seal('release-1', [], [], new KeyMaterial(random_bytes(32)), random_bytes(12));
    }

    public function testRevisionOneCustomUsesRevisionTwoLimits(): void
    {
        $key = new KeyMaterial(str_repeat("\x11", 32));
        $nested = [];
        for ($i = 0; $i < 8; ++$i) $nested = ['a' => $nested];
        $descriptor = new MetaDescriptor();
        foreach ([[], $nested['a'], ['x' => array_fill(0, 255, null)], ['x' => str_repeat('x', 65528)]] as $valid) {
            $bytes = $descriptor->seal('release-1', [], $valid, $key);
            self::assertSame($valid, $descriptor->open($bytes, 'release-1', $key)['custom']);
        }
        foreach ([$nested, ['x' => array_fill(0, 256, null)], ['x' => str_repeat('x', 65529)]] as $invalid) {
            try {
                $descriptor->seal('release-1', [], $invalid, $key);
                self::fail('Revision 1 custom budget exceeded.');
            } catch (\LengthException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testCompactCustomBudgets(): void
    {
        self::assertSame(['map', [['items', ['list', [true, null, 1.5]]]]], CompactMapping::custom(['items' => [true, null, 1.5]]));
        $nested = [];
        for ($i = 0; $i < 8; ++$i) $nested = ['a' => $nested];
        foreach ([$nested, ['x' => array_fill(0, 256, 0)], ['x' => str_repeat('x', 65536)],
            ['x' => INF], ['x' => 9007199254740992], ['x' => new \stdClass()], [1]] as $invalid) {
            try {
                CompactMapping::custom($invalid);
                self::fail('Invalid custom data accepted.');
            } catch (\InvalidArgumentException | \LengthException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }
}
