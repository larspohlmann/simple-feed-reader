<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\StoryBuildPolicy;

use App\Entity\Entry;
use App\Enum\FeedLanguage;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\StoredStoryModel;
use App\Service\Curation\Trending\Model\StoryBuildModel;
use App\Service\Curation\Trending\Model\StoryMemberModel;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Pass\HeadlineWindow;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Curation\Trending\StoryBuildPolicy\DayStoryBuildPolicy;
use App\Service\Curation\Trending\StoryMatching;
use App\Tests\DbTestCase;
use App\Tests\Support\StemmingWiring;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use Symfony\Component\Clock\MockClock;

final class DayStoryBuildPolicyTest extends DbTestCase
{
    public function testAttachesAndPrunesNothing(): void
    {
        $policy = new DayStoryBuildPolicy(
            new StoryMatching(),
            TrendingWiring::fallbackTitles($this->entityManager),
        );
        $group = new TrendingStoryModel(
            [new StoryMemberModel(1, 101, null), new StoryMemberModel(2, 101, null)],
            new \DateTimeImmutable('2031-05-14 08:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2031-05-14 09:00:00', new \DateTimeZone('UTC')),
        );
        $match = $policy->match(
            self::emptyRun(),
            [$group],
            [new StoredStoryModel(7, [1, 2]), new StoredStoryModel(9, [1, 2])],
        );

        $fixtures = new TrendingFixtures($this->entityManager);
        $old = $fixtures->entry($fixtures->feed('old'), 'Old', '2031-05-01 08:00:00');
        $fixtures->story(TrendingWindow::Day, '2031-05-01 08:00:00', $old);
        $builtAt = new \DateTimeImmutable('2031-05-14 12:00:00', new \DateTimeZone('UTC'));
        $pruned = $policy->prune(new StoryBuildModel(
            $fixtures->owner()->requireId(),
            TrendingWindow::Day,
            $builtAt->modify('-7 days'),
            $builtAt,
        ));

        self::assertSame(7, $match->assignments[0]->storyId);
        self::assertSame([], $match->merges);
        self::assertSame(0, $pruned);
        $remaining = $this->entityManager->getConnection()->fetchFirstColumn('SELECT id FROM trending_story');
        self::assertCount(1, $remaining);
    }

    public function testATitledStoryWhoseFallbackEntryAgedOutIsTitledAgain(): void
    {
        $fixtures = new TrendingFixtures($this->entityManager);
        $titles = [
            '2031-05-13 13:00:00' => 'Hafenstreik legt Hamburg lahm',
            '2031-05-14 06:00:00' => 'Hafenstreik in Hamburg: Terminals lahm',
            '2031-05-14 07:00:00' => 'Streik legt Hamburg lahm',
        ];
        $entries = [];
        foreach (array_keys($titles) as $index => $time) {
            $feed = $fixtures->feed('outlet' . $index);
            $feed->recordTraits($feed->getTraits()->withLanguage(FeedLanguage::German));
            $entries[] = $fixtures->article($feed, $titles[$time], $time, $feed->getUrl() . '/' . $index);
        }
        $fixtures->flush();
        $ids = array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
        $grouping = TrendingWiring::grouping($this->entityManager, new MockClock('2031-05-14 12:00:00', 'UTC'));
        $run = $grouping->collect($fixtures->owner()->requireId(), TrendingWindow::Day);
        $policy = new DayStoryBuildPolicy(new StoryMatching(), TrendingWiring::fallbackTitles($this->entityManager));

        $match = $policy->match($run, $grouping->stories($run), [new StoredStoryModel(7, $ids, $ids[0], true)]);

        self::assertCount(1, $match->assignments);
        self::assertNotNull($match->assignments[0]->fallbackTitle);
        self::assertNotSame($ids[0], $match->assignments[0]->fallbackTitle->entryId);
    }

    private static function emptyRun(): TrendingRun
    {
        return new TrendingRun(
            TrendingWindow::Day,
            new \DateTimeImmutable('2031-05-13 12:00:00', new \DateTimeZone('UTC')),
            new HeadlineWindow(TrendingWiring::filler(), StemmingWiring::equivalents()),
        );
    }
}
