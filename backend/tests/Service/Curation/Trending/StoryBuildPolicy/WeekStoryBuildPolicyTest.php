<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\StoryBuildPolicy;

use App\Enum\FeedLanguage;
use App\Enum\TrendingWindow;
use App\Repository\TrendingStoryHistoryRepository;
use App\Service\Curation\Trending\Model\StoredStoryModel;
use App\Service\Curation\Trending\Model\StoryBuildModel;
use App\Service\Curation\Trending\Model\StoryMemberModel;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Pass\HeadlineWindow;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Curation\Trending\StoryBuildPolicy\WeekStoryBuildPolicy;
use App\Service\Curation\Trending\StoryMatching;
use App\Service\Curation\Trending\StorySagas;
use App\Tests\DbTestCase;
use App\Tests\Support\StemmingWiring;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use Symfony\Component\Clock\MockClock;

final class WeekStoryBuildPolicyTest extends DbTestCase
{
    public function testReshapesAndPrunesOutsideTheWeek(): void
    {
        $policy = new WeekStoryBuildPolicy(
            new StoryMatching(),
            new TrendingStoryHistoryRepository($this->entityManager),
            TrendingWiring::fallbackTitles($this->entityManager),
            new StorySagas(),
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
        $fixtures->story(TrendingWindow::Week, '2031-05-01 08:00:00', $old);
        $builtAt = new \DateTimeImmutable('2031-05-14 12:00:00', new \DateTimeZone('UTC'));
        $pruned = $policy->prune(new StoryBuildModel(
            $fixtures->owner()->requireId(),
            TrendingWindow::Week,
            $builtAt->modify('-7 days'),
            $builtAt,
        ));

        self::assertCount(1, $match->merges);
        self::assertSame(1, $pruned);
        $remaining = $this->entityManager->getConnection()->fetchFirstColumn('SELECT id FROM trending_story');
        self::assertCount(0, $remaining);
    }

    public function testAnUnchangedStoryWhoseFallbackEntryAgedOutIsTitledAgain(): void
    {
        $fixtures = new TrendingFixtures($this->entityManager);
        $ids = TrendingFixtures::entryIds($fixtures->outlets(FeedLanguage::German, [
            '2031-05-13 13:00:00' => 'Hafenstreik legt Hamburg lahm',
            '2031-05-14 06:00:00' => 'Hafenstreik in Hamburg: Terminals lahm',
            '2031-05-14 07:00:00' => 'Streik legt Hamburg lahm',
        ]));
        $grouping = TrendingWiring::grouping($this->entityManager, new MockClock('2031-05-14 12:00:00', 'UTC'));
        $run = $grouping->collect($fixtures->owner()->requireId(), TrendingWindow::Week);
        $policy = new WeekStoryBuildPolicy(
            new StoryMatching(),
            new TrendingStoryHistoryRepository($this->entityManager),
            TrendingWiring::fallbackTitles($this->entityManager),
            new StorySagas(),
        );

        $match = $policy->match($run, $grouping->stories($run), [new StoredStoryModel(7, $ids, $ids[0], true)]);

        self::assertCount(1, $match->assignments);
        self::assertNotNull($match->assignments[0]->fallbackTitle);
        self::assertNotSame($ids[0], $match->assignments[0]->fallbackTitle->entryId);
    }

    public function testTwoEventsOfOneSagaBecomeOneWeekStory(): void
    {
        $fixtures = new TrendingFixtures($this->entityManager);
        $fixtures->outlets(FeedLanguage::German, [
            '2031-05-10 08:00:00' => 'Kalbo Paskel Gimbor Hodrin',
            '2031-05-10 08:10:00' => 'Kalbo Paskel Gimbor Hodrin',
            '2031-05-10 08:20:00' => 'Kalbo Paskel Gimbor Hodrin',
            '2031-05-13 08:00:00' => 'Kalbo Paskel Gimbor Lumpo',
            '2031-05-13 08:10:00' => 'Kalbo Paskel Gimbor Lumpo',
            '2031-05-13 08:20:00' => 'Kalbo Paskel Gimbor Lumpo',
        ]);
        $grouping = TrendingWiring::grouping($this->entityManager, new MockClock('2031-05-14 12:00:00', 'UTC'));
        $run = $grouping->collect($fixtures->owner()->requireId(), TrendingWindow::Week);
        $events = $grouping->stories($run);
        self::assertCount(2, $events);

        $match = $this->policy()->match($run, $events, []);

        self::assertCount(1, $match->assignments);
        self::assertCount(6, $match->assignments[0]->group->members);
    }

    private function policy(): WeekStoryBuildPolicy
    {
        return new WeekStoryBuildPolicy(
            new StoryMatching(),
            new TrendingStoryHistoryRepository($this->entityManager),
            TrendingWiring::fallbackTitles($this->entityManager),
            new StorySagas(),
        );
    }

    private static function emptyRun(): TrendingRun
    {
        return new TrendingRun(
            TrendingWindow::Week,
            new \DateTimeImmutable('2031-05-13 12:00:00', new \DateTimeZone('UTC')),
            new HeadlineWindow(TrendingWiring::filler(), StemmingWiring::equivalents()),
        );
    }
}
