<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Entity\Feed;
use App\Enum\ShareEnrichmentKind;
use App\Enum\TrendingWindow;
use App\Repository\CollapseScope;
use App\Repository\EntryAliases;
use App\Repository\EntryDuplicateAttacher;
use App\Repository\EntryListRepository;
use App\Repository\EntryQuery;
use App\Repository\EntryRepository;
use App\Repository\ShareEnrichmentRepository;
use App\Repository\YourStreamSourceRepository;
use App\Service\Curation\Trending\SnapshotBuilder\TrendingSnapshotBuilder;
use App\Service\Curation\Trending\StoryTitleTask;
use App\Service\Curation\YourStream\InterestArticles;
use App\Service\Curation\YourStream\Pass\InterestTally;
use App\Service\Curation\YourStream\YourStreamBackground;
use App\Service\Curation\YourStream\YourStreamWordBuilder\YourStreamWordBuilder;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Search\Membership\SettledCeiling;
use App\Service\Operations\Maintenance\MaintenanceSweep\SavedSearchMembershipsTickSweep;
use App\Tests\Performance\Plan\ScenarioKind;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final class BackgroundSweepScenarioTest extends PerfTestCase
{
    private const int SWEEP_WINDOW_SECONDS = 60;
    private const int INGEST_BATCH_SIZE = 50;

    public function testTrendingDayBuild(): void
    {
        $this->assertTrendingBuild(TrendingWindow::Day);
    }

    public function testTrendingWeekBuild(): void
    {
        $this->assertTrendingBuild(TrendingWindow::Week);
    }

    public function testStoryTitlesDue(): void
    {
        $task = $this->service(StoryTitleTask::class);
        $user = $this->mainUser();
        $now = $this->service(NaiveUtcClock::class)->now();
        self::assertGreaterThan(0, $this->seededIds()->countStoriesDueForTitle($user->requireId()));

        $this->assertScenario(ScenarioKind::Background, static fn () => $task->dueStoryIds($user, $now));
    }

    public function testYourStreamBackground(): void
    {
        $background = $this->service(YourStreamBackground::class);
        $pass = $background->buildSweepPass();
        $inputs = $this->service(InterestArticles::class)->collectInputs($this->mainUser()->requireId());
        $interests = new InterestTally();
        foreach ($this->service(YourStreamSourceRepository::class)->findEntries($inputs->articleIds) as $article) {
            $interests->recordArticle($pass->stemming->collectStemsWithWords($article));
        }
        $wantedStems = $interests->collectWantedStems();
        self::assertNotSame([], $wantedStems);

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $background->collectBackground($inputs->userId, $pass, $wantedStems),
        );
    }

    public function testYourStreamWords(): void
    {
        $builder = $this->service(YourStreamWordBuilder::class);
        $background = $this->service(YourStreamBackground::class);
        $inputs = $this->service(InterestArticles::class)->collectInputs($this->mainUser()->requireId());

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $builder->buildWords($inputs, $background->buildSweepPass()),
        );
    }

    public function testSettledCeilingAndMembershipTick(): void
    {
        $ceiling = $this->service(SettledCeiling::class);
        $sweep = $this->service(SavedSearchMembershipsTickSweep::class);
        $deadline = $this->service(NaiveUtcClock::class)->now()->modify('+' . self::SWEEP_WINDOW_SECONDS . ' seconds');

        $this->assertScenario(ScenarioKind::Background, static function () use ($ceiling, $sweep, $deadline): void {
            $ceiling->readSettledCeiling();
            $sweep->run($deadline);
        });
    }

    public function testCopiesByUrlHash(): void
    {
        $attacher = $this->service(EntryDuplicateAttacher::class);
        $userId = $this->mainUser()->requireId();
        $survivors = $this->service(EntryListRepository::class)->listForUser(new EntryQuery($userId));
        $scope = CollapseScope::fromScope(static function (QueryBuilder $qb, EntryAliases $aliases): void {
        });

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $attacher->attachDuplicates($survivors, $scope, $userId),
        );
    }

    public function testExistingUrlHashesOfAFeed(): void
    {
        $entries = $this->service(EntryRepository::class);
        $feed = $this->findFeed($this->seededIds()->findBusiestFeedId($this->mainUser()->requireId()));
        $hashes = $this->seededIds()->findUrlHashes($feed->requireId(), self::INGEST_BATCH_SIZE);

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $entries->findExistingUrlHashes($feed, $hashes),
        );
    }

    public function testPendingShareEnrichmentOfASocialFeed(): void
    {
        $enrichments = $this->service(ShareEnrichmentRepository::class);
        $feed = $this->findFeed($this->seededIds()->findNetworkFeedId($this->mainUser()->requireId()));

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $enrichments->hasPendingForFeed($feed, ShareEnrichmentKind::LinkCards),
        );
    }

    private function assertTrendingBuild(TrendingWindow $window): void
    {
        $builder = $this->service(TrendingSnapshotBuilder::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(ScenarioKind::Background, static fn () => $builder->build($userId, $window));
    }

    private function findFeed(int $feedId): Feed
    {
        $feed = $this->service(EntityManagerInterface::class)->find(Feed::class, $feedId);
        self::assertInstanceOf(Feed::class, $feed);

        return $feed;
    }
}
