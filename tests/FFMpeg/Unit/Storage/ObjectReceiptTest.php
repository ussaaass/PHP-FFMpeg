<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Storage;

use FFMpeg\Storage\{ObjectReceipt, UploadException};
use PHPUnit\Framework\TestCase;

final class ObjectReceiptTest extends TestCase
{
    public function testEqualValuesDoNotRequireTheSameInstance(): void
    {
        $left = new ObjectReceipt(7, '"same"', '00', 'marker');
        $right = new ObjectReceipt(7, '"same"', '00', 'marker');
        self::assertNotSame($left, $right);
        self::assertTrue($left->matches($right));
        self::assertTrue($right->matches($left));
        self::assertSame('00', $left->version());
        self::assertFalse($left->matches(null));
    }

    public function testEveryFieldMustMatchExactly(): void
    {
        $receipt = new ObjectReceipt(7, '"same"', '1', '1');
        foreach ([new ObjectReceipt(8, '"same"', '1', '1'), new ObjectReceipt(7, '"Same"', '1', '1'),
            new ObjectReceipt(7, '"same"', '01', '1'), new ObjectReceipt(7, '"same"', '1', '01'),
            new ObjectReceipt(7, '"same"', '1', null)] as $other) {
            self::assertFalse($receipt->matches($other));
        }
    }

    /** @dataProvider differentVersions */
    public function testOpaqueVersions(?string $a, ?string $b): void
    {
        $left = new ObjectReceipt(0, '"same"', $a, null);
        $right = new ObjectReceipt(0, '"same"', $b, null);
        self::assertSame($a, $left->version());
        self::assertSame($b, $right->version());
        self::assertFalse($left->matches($right));
    }

    public static function differentVersions(): array
    {
        return [[null, 'null'], [null, '0'], ['0', '00'], ['1', '1e0'], ['a', 'A'],
            [str_repeat('9', 128), str_repeat('9', 127).'8']];
    }

    /** @dataProvider invalidVersions */
    public function testRejectsInvalidVersions(string $version): void
    {
        $this->expectException(UploadException::class);
        $this->expectExceptionMessage('invalid_response');
        new ObjectReceipt(0, '"same"', $version, null);
    }

    public static function invalidVersions(): array
    {
        return [[''], [' 1'], ["1\t"], ["1\x7f"], ['版本'], [str_repeat('1', 1025)]];
    }
}
