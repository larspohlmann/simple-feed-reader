<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\EntryTrait;
use PHPUnit\Framework\TestCase;

final class EntryTraitTest extends TestCase
{
    public function testStoredNamesAndBitsStayAsTheyAre(): void
    {
        self::assertSame(['youtube_short' => 1], array_column(array_map(
            static fn (EntryTrait $trait): array => [$trait->value, $trait->bit()],
            EntryTrait::cases(),
        ), 1, 0));
    }

    public function testEveryBitIsItsOwnPowerOfTwoInASignedInt(): void
    {
        $bits = array_map(static fn (EntryTrait $trait): int => $trait->bit(), EntryTrait::cases());

        self::assertSame($bits, array_values(array_unique($bits)));
        foreach ($bits as $bit) {
            self::assertGreaterThan(0, $bit);
            self::assertLessThan(2 ** 31, $bit);
            self::assertSame(0, $bit & ($bit - 1));
        }
    }
}
