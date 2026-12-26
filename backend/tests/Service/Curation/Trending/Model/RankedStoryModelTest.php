<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Model;

use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\StoryLifespanModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RankedStoryModelTest extends TestCase
{
    #[DataProvider('newSourceCounts')]
    public function testAStoryIsRisingFromThreeNewSourcesOn(int $newSourceCount, bool $rising): void
    {
        $seen = new \DateTimeImmutable('2031-05-14 10:00:00');
        $story = new RankedStoryModel(1, 5, $seen, new StoryLifespanModel($seen, $seen), $newSourceCount);

        self::assertSame($rising, $story->isRising());
    }

    /** @return iterable<string, array{int, bool}> */
    public static function newSourceCounts(): iterable
    {
        yield 'one below the threshold' => [2, false];
        yield 'at the threshold' => [3, true];
    }
}
