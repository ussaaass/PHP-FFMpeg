<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Storage;

use FFMpeg\Storage\{TransferControl, UploadException};
use PHPUnit\Framework\TestCase;

final class TransferControlTest extends TestCase
{
    /** @dataProvider budgets */
    public function testBudgets(?float $overall, array $stages, ?float $object, string $stage): void
    {
        $now = 0;
        $root = new TransferControl(seconds: $overall, stageSeconds: $stages, objectSeconds: $object,
            clock: static function () use (&$now): int { return $now; });
        $control = $object === null ? $root : $root->forObject()->forObject();
        $control->guard($stage);
        $now = 1000000000;
        $this->expectException(UploadException::class);
        $this->expectExceptionMessage('deadline ('.$stage.')');
        $control->guard($stage);
    }

    public static function budgets(): array
    {
        return [
            [1, [], null, 'request'], [null, ['verify' => 1], null, 'verify'],
            [null, [], 1, 'verify'], [null, ['source' => 2, 'verify' => 1], 3, 'verify'],
            [null, ['source' => 2, 'verify' => 3], 1, 'verify'],
        ];
    }

    /** @dataProvider invalidBudgets */
    public function testInvalidBudgets(float $value): void
    {
        foreach ([['seconds' => $value], ['stageSeconds' => ['verify' => $value]], ['objectSeconds' => $value]] as $args) {
            try {
                new TransferControl(...$args);
                self::fail('Invalid budget accepted');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('deadline', $error->getMessage());
            }
        }
    }

    public static function invalidBudgets(): array { return [[-1], [0], [NAN], [INF]]; }

    public function testStageBudgetSpansChildrenAndNewObjectsHaveFreshBudgets(): void
    {
        $now = 0;
        $root = new TransferControl(stageSeconds: ['verify' => 3], objectSeconds: 2,
            clock: static function () use (&$now): int { return $now; });
        $root->forObject()->guard('verify');
        $now = 2500000000;
        $next = $root->forObject();
        $next->guard('verify');
        $now = 3000000000;
        $next->guard('source');
        $this->expectExceptionMessage('deadline (verify)');
        $next->guard('verify');
    }
}
