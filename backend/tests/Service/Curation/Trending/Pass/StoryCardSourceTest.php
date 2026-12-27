<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Pass;

use App\Repository\EntryListRow;
use App\Repository\EntryListRowMarks;
use App\Repository\EntryListRowSubscription;
use App\Service\Curation\Trending\Model\NewSourcesModel;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ShownRowModel;
use App\Service\Curation\Trending\Model\StoryHeadingModel;
use App\Service\Curation\Trending\Model\StoryLifespanModel;
use App\Service\Curation\Trending\Pass\StoryCardSource;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;

final class StoryCardSourceTest extends DbTestCase
{
    public function testAStoryWhoseRowsVanishedBetweenTheQueriesGetsNoCardAndTheNextOneStillDoes(): void
    {
        $fixtures = new TrendingFixtures($this->entityManager);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Alpha', '2031-05-14 08:00:00');
        $fixtures->flush();
        $row = new EntryListRow(
            $entry,
            new EntryListRowSubscription(1, 'Alpha'),
            new EntryListRowMarks(
                isHidden: false,
                favoritedAt: null,
                keptAt: null,
                isLiked: false,
                viewedAt: null,
                sharedAt: null,
                computedSortInstant: null,
            ),
            null,
        );
        $source = new StoryCardSource(
            [5 => [101, 102], 6 => [$entry->requireId()]],
            [],
            [$entry->requireId() => new ShownRowModel($row, 'article')],
            [6 => 0],
            [6 => 0],
            [],
            [6 => 9],
        );

        $wider = self::rankedStory(6, outletCount: 4);

        $cards = $source->buildCards([self::rankedStory(5, outletCount: 3), $wider]);

        self::assertCount(1, $cards);
        self::assertSame($entry, $cards[0]->articles->lead->row->entry);
        self::assertEquals($wider->withMemberCount(9), $cards[0]->story);
        self::assertTrue($cards[0]->viewed);
        self::assertTrue($cards[0]->followed);
    }

    public function testAStoryWithoutAnyEntryIdsGetsNoCard(): void
    {
        self::assertSame([], (new StoryCardSource([], [], [], [], [], [], []))->buildCards([
            self::rankedStory(7, outletCount: 3),
        ]));
    }

    public function testACardCarriesItsStoryTitle(): void
    {
        $fixtures = new TrendingFixtures($this->entityManager);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Alpha', '2031-05-14 08:00:00');
        $fixtures->flush();
        $row = new EntryListRow(
            $entry,
            new EntryListRowSubscription(1, 'Alpha'),
            new EntryListRowMarks(
                isHidden: false,
                favoritedAt: null,
                keptAt: null,
                isLiked: false,
                viewedAt: null,
                sharedAt: null,
                computedSortInstant: null,
            ),
            null,
        );
        $source = new StoryCardSource(
            [6 => [$entry->requireId()]],
            [],
            [$entry->requireId() => new ShownRowModel($row, 'article')],
            [],
            [],
            [6 => new StoryHeadingModel('Hafenstreik in Hamburg', 'Die Arbeit ruht.')],
            [],
        );

        $cards = $source->buildCards([
            self::rankedStory(6, outletCount: 4),
        ]);

        self::assertEquals(
            new StoryHeadingModel('Hafenstreik in Hamburg', 'Die Arbeit ruht.'),
            $cards[0]->story->heading,
        );
        self::assertSame(0, $cards[0]->story->memberCount);
    }

    private static function rankedStory(int $storyId, int $outletCount): RankedStoryModel
    {
        return new RankedStoryModel(
            $storyId,
            $outletCount,
            new \DateTimeImmutable('2031-05-14 10:00:00'),
            new StoryLifespanModel(
                new \DateTimeImmutable('2031-05-14 08:00:00'),
                new \DateTimeImmutable('2031-05-14 10:00:00'),
            ),
            new NewSourcesModel(0, new \DateTimeImmutable('2031-05-14 08:00:00')),
        );
    }
}
