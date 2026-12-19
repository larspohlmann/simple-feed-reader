<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Pass;

use App\Repository\EntryListRow;
use App\Repository\EntryListRowMarks;
use App\Repository\EntryListRowSubscription;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ShownRowModel;
use App\Service\Curation\Trending\Model\StoryHeadingModel;
use App\Service\Curation\Trending\Model\StoryLifespanModel;
use App\Service\Curation\Trending\Model\StoryReaderStateModel;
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
                isFavorite: false,
                isKept: false,
                isLiked: false,
                viewedAt: null,
                sharedAt: null,
            ),
            null,
        );
        $source = new StoryCardSource(
            [5 => [101, 102], 6 => [$entry->requireId()]],
            [$entry->requireId() => new ShownRowModel($row, 'article')],
            [6 => new StoryReaderStateModel(true, true, [$entry->requireId()])],
            [],
        );

        $lastSeen = new \DateTimeImmutable('2031-05-14 10:00:00');
        $wider = new RankedStoryModel(6, 4, $lastSeen, self::lifespan());

        $cards = $source->buildCards([new RankedStoryModel(5, 3, $lastSeen, self::lifespan()), $wider]);

        self::assertCount(1, $cards);
        self::assertSame($entry, $cards[0]->articles->lead->row->entry);
        self::assertEquals($wider, $cards[0]->story);
        self::assertEquals(new StoryReaderStateModel(true, true, [$entry->requireId()]), $cards[0]->readerState);
    }

    public function testAStoryWithoutAnyEntryIdsGetsNoCard(): void
    {
        self::assertSame([], (new StoryCardSource([], [], [], []))->buildCards([
            new RankedStoryModel(7, 3, new \DateTimeImmutable('2031-05-14 10:00:00'), self::lifespan()),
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
                isFavorite: false,
                isKept: false,
                isLiked: false,
                viewedAt: null,
                sharedAt: null,
            ),
            null,
        );
        $source = new StoryCardSource(
            [6 => [$entry->requireId()]],
            [$entry->requireId() => new ShownRowModel($row, 'article')],
            [],
            [6 => new StoryHeadingModel('Hafenstreik in Hamburg', 'Die Arbeit ruht.')],
        );

        $cards = $source->buildCards([
            new RankedStoryModel(6, 4, new \DateTimeImmutable('2031-05-14 10:00:00'), self::lifespan()),
        ]);

        self::assertEquals(
            new StoryHeadingModel('Hafenstreik in Hamburg', 'Die Arbeit ruht.'),
            $cards[0]->story->heading,
        );
    }

    private static function lifespan(): StoryLifespanModel
    {
        return new StoryLifespanModel(
            new \DateTimeImmutable('2031-05-14 08:00:00'),
            new \DateTimeImmutable('2031-05-14 10:00:00'),
        );
    }
}
