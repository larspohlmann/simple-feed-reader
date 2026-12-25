<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\LabelPositions;
use App\Enum\LabelCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LabelPositionsTest extends TestCase
{
    public function testASharedPositionHoldsInEveryCollection(): void
    {
        $positions = LabelPositions::fromSharedPosition(4);

        foreach (LabelCollection::cases() as $collection) {
            self::assertSame(4, $positions->getPositionIn($collection));
        }
    }

    #[DataProvider('moves')]
    public function testWithPositionInChangesTheNamedCollectionOnly(
        LabelCollection $collection,
        LabelPositions $expected,
    ): void {
        $positions = new LabelPositions(1, 2, 3);

        $moved = $positions->withPositionIn($collection, 9);

        self::assertEquals($expected, $moved);
        self::assertSame(9, $moved->getPositionIn($collection));
        self::assertEquals(new LabelPositions(1, 2, 3), $positions);
    }

    /** @return iterable<string, array{LabelCollection, LabelPositions}> */
    public static function moves(): iterable
    {
        yield 'labeled' => [LabelCollection::Labeled, new LabelPositions(9, 2, 3)];
        yield 'favorites' => [LabelCollection::Favorites, new LabelPositions(1, 9, 3)];
        yield 'kept' => [LabelCollection::Kept, new LabelPositions(1, 2, 9)];
    }
}
