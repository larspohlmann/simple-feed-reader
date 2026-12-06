<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use PHPUnit\Framework\TestCase;

final class SeedRandomTest extends TestCase
{
    public function testTheSameSeedGivesTheSameSequence(): void
    {
        self::assertSame($this->drawSequence(new SeedRandom()), $this->drawSequence(new SeedRandom()));
    }

    public function testAnotherSeedGivesAnotherSequence(): void
    {
        self::assertNotSame($this->drawSequence(new SeedRandom()), $this->drawSequence(new SeedRandom(1)));
    }

    public function testDrawsStayWithinTheirBounds(): void
    {
        $random = new SeedRandom();

        for ($index = 0; $index < 200; ++$index) {
            self::assertThat($random->pickInt(3, 5), self::logicalAnd(
                self::greaterThanOrEqual(3),
                self::lessThanOrEqual(5),
            ));
            self::assertContains($random->pickFrom(['a', 'b']), ['a', 'b']);
        }
        self::assertFalse($random->isChance(0.0));
        self::assertTrue($random->isChance(1.0));
    }

    public function testPickSomeReturnsDistinctValuesOfTheList(): void
    {
        $picked = (new SeedRandom())->pickSome([10, 20, 30, 40, 50], 3);

        self::assertCount(3, $picked);
        self::assertSame($picked, array_values(array_unique($picked)));
        self::assertSame([], array_diff($picked, [10, 20, 30, 40, 50]));
    }

    public function testPickSomeOfEverythingReturnsTheWholeList(): void
    {
        self::assertSame([1, 2], (new SeedRandom())->pickSome([1, 2], 5));
    }

    /** @return list<int|bool|string> */
    private function drawSequence(SeedRandom $random): array
    {
        $sequence = [];
        for ($index = 0; $index < 20; ++$index) {
            $sequence[] = $random->pickInt(0, 1_000_000);
            $sequence[] = $random->isChance(0.5);
            $sequence[] = $random->pickFrom(['red', 'green', 'blue']);
        }

        return $sequence;
    }
}
