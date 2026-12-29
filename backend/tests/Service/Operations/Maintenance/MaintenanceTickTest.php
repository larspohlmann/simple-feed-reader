<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\PlannedTaskRun;
use App\Entity\SavedSearch;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\PlannedTaskMissReason;
use App\Repository\FeedRepository;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Content\LinkCard\Model\LinkCardSweepReportModel;
use App\Service\Content\Transcript\TranscriptSweep;
use App\Service\Curation\Recommendation\Run\ForYouSweep;
use App\Service\Curation\StoryAi\StoryAiSweep;
use App\Service\Curation\Trending\Model\TrendingRebuildReportModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Ingestion\Refresh\RefreshCatchUp;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunner;
use App\Service\Library\EpubExport\EpubExportSweep;
use App\Service\Operations\Logging\Loki\LokiClient;
use App\Service\Operations\Logging\Loki\LokiSpoolShipper;
use App\Service\Operations\Logging\Loki\Model\LokiSpoolReportModel;
use App\Service\Operations\Maintenance\MaintenanceSweep\DigestsTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\EpubExportsTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\HiddenProfilesTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\ImageVerificationTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\LinkCardsTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\LinkResolutionsTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\MaintenanceSweepInterface;
use App\Service\Operations\Maintenance\MaintenanceSweep\PrivateFeedSyncTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\ProfileImagesTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\RecommendationsTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\SavedSearchMembershipsTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\StoryAiTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\TranscriptsTickSweep;
use App\Service\Operations\Maintenance\MaintenanceSweep\TrendingTickSweep;
use App\Service\Operations\Maintenance\MaintenanceTick;
use App\Service\Operations\Maintenance\Model\MaintenanceTickReportModel;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Service\Operations\PlannedTask\PlannedTaskRecorder;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Service\Outbound\Mail\Digest\SendDueDigests;
use App\Service\Social\Bluesky\BlueskyProfilePictures;
use App\Service\Social\Bluesky\HiddenProfileSwitchSweep;
use App\Service\Social\Bluesky\Model\HiddenProfileModel;
use App\Service\Social\Bluesky\Model\HiddenProfileSwitchReportModel;
use App\Service\Social\Bluesky\ProfileVisibilityCache;
use App\Service\Social\BlueskyPost\AppViewClient;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Model\ProfileImageSweepReportModel;
use App\Service\Social\Social\ProfileImageSweep;
use App\Tests\DbTestCase;
use App\Tests\Support\ClockStampingCandidates;
use App\Tests\Support\ClockStampingMatcher;
use App\Tests\Support\DuplicateKeyViolation;
use App\Tests\Support\FlushFailingEntityManager;
use App\Tests\Support\ImageVerificationSweepWiring;
use App\Tests\Support\LinkCardSweepWiring;
use App\Tests\Support\LinkLandingWiring;
use App\Tests\Support\LinkResolutionSweepWiring;
use App\Tests\Support\MaintenanceTickOverrides;
use App\Tests\Support\MembershipSweepFactory;
use App\Tests\Support\PrivateFeedSyncWiring;
use App\Tests\Support\QueuedLinkPosts;
use App\Tests\Support\RecordingMaintenanceSweep;
use App\Tests\Support\RecordingSavedSearchMatcher;
use App\Tests\Support\RecordingSweepReport;
use App\Tests\Support\RefreshRunners;
use App\Tests\Support\ShareLinkCardsWiring;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\StageStamps;
use App\Tests\Support\StubFeedFetcher;
use App\Tests\Support\StubGuardedImageDownloader;
use App\Tests\Support\StubHiddenProfiles;
use App\Tests\Support\StubLokiEndpoint;
use App\Tests\Support\StubPassFetcher;
use App\Tests\Support\StubSocialCandidates;
use App\Tests\Support\TaggedItemOf;
use App\Tests\Support\TickingClock;
use App\Tests\Support\TrendingWiring;
use App\Tests\Support\UnusedFeatureUse;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;

final class MaintenanceTickTest extends DbTestCase
{
    private const int TICK_WINDOW_SECONDS = 25;
    private const int TRENDING_FIRST_BUILDS_SECONDS = 30;

    public function testRunProducesAReportCarryingBothHalves(): void
    {
        $tick = self::getContainer()->get(MaintenanceTick::class);
        self::assertInstanceOf(MaintenanceTick::class, $tick);

        $report = $tick->run();

        // The shared test database may hold other classes' rows: this proves the sweeps ran, not their counts.
        self::assertFalse($report->refresh->isAborted());
        self::assertFalse($report->sweeps->skipped);
    }

    /** An aborted refresh closed the shared EntityManager, so the sweeps must not run. */
    public function testSkipsEverySweepWhenRefreshAborts(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $sweep = new RecordingMaintenanceSweep();

        $report = $this->tickOver($this->abortingRefreshRunner($clock), ['recording' => $sweep], $clock)->run();

        self::assertTrue($report->refresh->isAborted());
        self::assertTrue($report->sweeps->skipped);
        self::assertSame([], $sweep->deadlines);
        self::assertEquals(['recording' => RecordingMaintenanceSweep::idle()], $report->sweeps->reports);
        self::assertEquals(new LokiSpoolReportModel(0, 0), $report->logShipping);
    }

    public function testASweepThatClosesTheManagerLeavesTheNextOneAnOpenManager(): void
    {
        $entityManager = $this->entityManager;
        $closing = new class ($entityManager) implements MaintenanceSweepInterface {
            public function __construct(private readonly EntityManagerInterface $entityManager)
            {
            }

            public function run(\DateTimeImmutable $deadline): RecordingSweepReport
            {
                $this->entityManager->close();

                return RecordingMaintenanceSweep::ran();
            }

            public function plannedTasks(): array
            {
                return [PlannedTask::Digests];
            }

            public function idleReport(): RecordingSweepReport
            {
                return RecordingMaintenanceSweep::idle();
            }
        };
        $flushing = new class ($entityManager) implements MaintenanceSweepInterface {
            public function __construct(private readonly EntityManagerInterface $entityManager)
            {
            }

            public function run(\DateTimeImmutable $deadline): RecordingSweepReport
            {
                $this->entityManager->persist(new Feed('https://example.com/after-a-closed-manager.xml'));
                $this->entityManager->flush();

                return RecordingMaintenanceSweep::ran();
            }

            public function plannedTasks(): array
            {
                return [PlannedTask::Digests];
            }

            public function idleReport(): RecordingSweepReport
            {
                return RecordingMaintenanceSweep::idle();
            }
        };
        $clock = new MockClock('2026-11-27 10:00:00');
        $tick = $this->tickOver(
            RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
                ->build(new StubPassFetcher(), new StubFeedFetcher()),
            ['closing' => $closing, 'flushing' => $flushing],
            $clock,
        );

        $tick->run();

        self::assertTrue($this->entityManager->isOpen());
        $feeds = self::getContainer()->get(FeedRepository::class);
        self::assertInstanceOf(FeedRepository::class, $feeds);
        self::assertNotNull($feeds->findOneBy(['url' => 'https://example.com/after-a-closed-manager.xml']));
    }

    public function testRunsEverySweepUpToTheEndOfTheTickWindowCountedFromItsStart(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $sweep = new RecordingMaintenanceSweep();
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());

        $report = $this->tickOver($refreshRunner, ['recording' => $sweep], $clock)->run();

        self::assertFalse($report->sweeps->skipped);
        self::assertEquals([
            new \DateTimeImmutable('2026-08-10 12:00:25', new \DateTimeZone('UTC')),
        ], $sweep->deadlines);
        self::assertEquals(['recording' => RecordingMaintenanceSweep::ran()], $report->sweeps->reports);
    }

    public function testEachSweepRecordsItsTasksAsATickRun(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());

        $this->tickOver($refreshRunner, ['recording' => new RecordingMaintenanceSweep()], $clock)->run();

        $record = $this->recordOf(PlannedTask::Digests);
        self::assertSame(PlannedTaskDriver::Tick, $record->getDriver());
        self::assertNotNull($record->getKeptUpAt());
        self::assertNull($record->getMissedAt());
    }

    public function testTheTickRecordsItselfAndItsRefresh(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());

        $this->tickOver($refreshRunner, ['recording' => new RecordingMaintenanceSweep()], $clock)->run();

        foreach ([PlannedTask::MaintenanceTick, PlannedTask::Refresh] as $task) {
            $record = $this->recordOf($task);
            self::assertSame(PlannedTaskDriver::Tick, $record->getDriver());
            self::assertNotNull($record->getKeptUpAt());
            self::assertNotNull($record->getFinishedAt());
        }
    }

    public function testAnAbortedRefreshRecordsAMissForEverySweepsTasks(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $sweeps = [
            'single' => new RecordingMaintenanceSweep(PlannedTask::Digests),
            'double' => new RecordingMaintenanceSweep(PlannedTask::Trending, PlannedTask::StoryAi),
        ];

        $this->tickOver($this->abortingRefreshRunner($clock), $sweeps, $clock)->run();

        foreach ([PlannedTask::Digests, PlannedTask::Trending, PlannedTask::StoryAi] as $task) {
            $record = $this->recordOf($task);
            self::assertSame(PlannedTaskMissReason::RefreshAborted, $record->getMissReason(), $task->value);
            self::assertNull($record->getKeptUpAt(), $task->value);
            self::assertSame(1, $record->getMissesSinceKeptUp(), $task->value);
        }
        self::assertNotNull($this->recordOf(PlannedTask::Refresh)->getFailedAt());
    }

    public function testAnInactiveSweepDoesNotRunAndRecordsAFinishedIdleRun(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $trending = new RecordingMaintenanceSweep(PlannedTask::Trending);
        $digests = new RecordingMaintenanceSweep(PlannedTask::Digests);
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());

        $report = $this->tickOver(
            $refreshRunner,
            ['trending' => $trending, 'digests' => $digests],
            $clock,
            self::activityWithout(PlannedTask::Trending),
        )->run();

        self::assertSame([], $trending->deadlines);
        self::assertCount(1, $digests->deadlines);
        self::assertEquals(RecordingMaintenanceSweep::idle(), $report->sweeps->reports['trending']);
        self::assertEquals(RecordingMaintenanceSweep::ran(), $report->sweeps->reports['digests']);
        $trendingRecord = $this->recordOf(PlannedTask::Trending);
        self::assertSame(PlannedTaskDriver::Tick, $trendingRecord->getDriver());
        self::assertNotNull($trendingRecord->getKeptUpAt());
        self::assertEquals($trendingRecord->getKeptUpAt(), $trendingRecord->getStartedAt());
        self::assertFalse($trendingRecord->isUnfinished());
        self::assertNull($trendingRecord->getMissedAt());
        self::assertNotNull($this->findRecordOf(PlannedTask::Digests));
    }

    public function testAPartlyActiveSweepRunsAndKeepsItsInactiveTasksRowsCurrent(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $sweep = new RecordingMaintenanceSweep(
            PlannedTask::RecommendationRunsStart,
            PlannedTask::ProfileRunsStart,
            PlannedTask::RecommendationRunsAdvance,
        );
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());
        $tickStartedAt = $this->wholeSecondNow();

        $this->tickOver(
            $refreshRunner,
            ['recommendations' => $sweep],
            $clock,
            self::activityWithout(PlannedTask::RecommendationRunsStart, PlannedTask::ProfileRunsStart),
        )->run();

        self::assertCount(1, $sweep->deadlines);
        self::assertNotNull($this->recordOf(PlannedTask::RecommendationRunsAdvance)->getKeptUpAt());
        foreach ([PlannedTask::RecommendationRunsStart, PlannedTask::ProfileRunsStart] as $task) {
            $record = $this->recordOf($task);
            self::assertSame(PlannedTaskDriver::Tick, $record->getDriver(), $task->value);
            self::assertGreaterThanOrEqual($tickStartedAt, $record->getKeptUpAt(), $task->value);
            self::assertLessThanOrEqual($this->wholeSecondNow(), $record->getKeptUpAt(), $task->value);
            self::assertFalse($record->isUnfinished(), $task->value);
            self::assertNull($record->getMissedAt(), $task->value);
        }
    }

    public function testAnAbortedRefreshRecordsNoMissForAnInactiveSweep(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $sweeps = [
            'trending' => new RecordingMaintenanceSweep(PlannedTask::Trending),
            'digests' => new RecordingMaintenanceSweep(PlannedTask::Digests),
        ];

        $report = $this->tickOver(
            $this->abortingRefreshRunner($clock),
            $sweeps,
            $clock,
            self::activityWithout(PlannedTask::Trending),
        )->run();

        self::assertNull($this->findRecordOf(PlannedTask::Trending));
        self::assertSame(PlannedTaskMissReason::RefreshAborted, $this->recordOf(PlannedTask::Digests)->getMissReason());
        self::assertSame(['trending', 'digests'], array_keys($report->sweeps->reports));
    }

    public function testTheTickReportKeepsEverySweepKey(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $sweeps = [
            'trending' => new RecordingMaintenanceSweep(PlannedTask::Trending),
            'digests' => new RecordingMaintenanceSweep(PlannedTask::Digests),
        ];
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());

        $report = $this->tickOver(
            $refreshRunner,
            $sweeps,
            $clock,
            self::activityWithout(PlannedTask::Trending, PlannedTask::Digests),
        )->run();

        self::assertSame(['trending', 'digests'], array_keys($report->sweeps->reports));
    }

    public function testATickAsksEachFeatureOnceForAllItsSweeps(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $feature = new UnusedFeatureUse(PlannedTask::Trending, PlannedTask::Digests);
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());

        $this->tickOver(
            $refreshRunner,
            [
                'trending' => new RecordingMaintenanceSweep(PlannedTask::Trending),
                'digests' => new RecordingMaintenanceSweep(PlannedTask::Digests),
            ],
            $clock,
            new PlannedTaskActivity([$feature]),
        )->run();

        self::assertSame(1, $feature->questions);
    }

    public function testAnAbortedTickAsksEachFeatureOnceForAllItsSweeps(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $feature = new UnusedFeatureUse(PlannedTask::Trending, PlannedTask::Digests);

        $this->tickOver(
            $this->abortingRefreshRunner($clock),
            [
                'trending' => new RecordingMaintenanceSweep(PlannedTask::Trending),
                'digests' => new RecordingMaintenanceSweep(PlannedTask::Digests),
            ],
            $clock,
            new PlannedTaskActivity([$feature]),
        )->run();

        self::assertSame(1, $feature->questions);
    }

    private static function activityWithout(PlannedTask $first, PlannedTask ...$others): PlannedTaskActivity
    {
        return new PlannedTaskActivity([new UnusedFeatureUse($first, ...$others)]);
    }

    private function wholeSecondNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(gmdate('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }

    private function findRecordOf(PlannedTask $task): ?PlannedTaskRun
    {
        $this->entityManager->clear();
        $runs = self::getContainer()->get(PlannedTaskRunRepository::class);
        self::assertInstanceOf(PlannedTaskRunRepository::class, $runs);

        return $runs->findAllByTask()[$task->value] ?? null;
    }

    public function testAThrowingSweepIsRecordedAsFailedAndRethrown(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());
        $throwing = new class implements MaintenanceSweepInterface {
            public function run(\DateTimeImmutable $deadline): RecordingSweepReport
            {
                throw new \RuntimeException('sweep broke');
            }

            public function plannedTasks(): array
            {
                return [PlannedTask::Digests];
            }

            public function idleReport(): RecordingSweepReport
            {
                return RecordingMaintenanceSweep::idle();
            }
        };
        $spoolDirectory = $this->buildSpoolDirectory();
        $tick = $this->tickWith($refreshRunner, ['throwing' => $throwing], $this->recorder(), $spoolDirectory);

        try {
            $tick->run();
            self::fail('The sweep failure must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('sweep broke', $exception->getMessage());
        }

        self::assertSame('sweep broke', $this->recordOf(PlannedTask::Digests)->getFailureMessage());
        self::assertNotNull($this->recordOf(PlannedTask::MaintenanceTick)->getFailedAt());
        self::assertSame([], glob($spoolDirectory . '/*.json'));
    }

    public function testAThrowingRecorderStillShipsTheLogSpoolAndRethrows(): void
    {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());
        $runs = self::getContainer()->get(PlannedTaskRunRepository::class);
        self::assertInstanceOf(PlannedTaskRunRepository::class, $runs);
        $brokenClock = new class implements SymfonyClockInterface {
            public function now(): \DateTimeImmutable
            {
                throw new \RuntimeException('recording broke');
            }

            public function sleep(float|int $seconds): void
            {
            }

            public function withTimeZone(\DateTimeZone|string $timezone): static
            {
                return $this;
            }
        };
        $spoolDirectory = $this->buildSpoolDirectory();
        $recorder = new PlannedTaskRecorder($runs, new NaiveUtcClock($brokenClock));
        $tick = $this->tickWith($refreshRunner, [], $recorder, $spoolDirectory);

        try {
            $tick->run();
            self::fail('The recording failure must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('recording broke', $exception->getMessage());
        }

        self::assertSame([], glob($spoolDirectory . '/*.json'));
    }

    private function buildSpoolDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/loki-tick-' . bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory . '/batch.json', '[]');

        return $directory;
    }

    /** @param array<string, MaintenanceSweepInterface> $sweeps */
    private function tickWith(
        RefreshRunner $refreshRunner,
        array $sweeps,
        PlannedTaskRecorder $recorder,
        string $spoolDirectory,
    ): MaintenanceTick {
        $clock = new MockClock('2026-08-10 12:00:00', 'UTC');

        return new MaintenanceTick(
            new RefreshCatchUp($refreshRunner, $this->entityManager, $clock),
            $sweeps,
            new LokiSpoolShipper(new LokiClient(new MockHttpClient(), new StubLokiEndpoint()), $spoolDirectory),
            $clock,
            new ManagerReopener($this->registry()),
            $recorder,
            new PlannedTaskActivity([]),
            self::TICK_WINDOW_SECONDS,
        );
    }

    private function recorder(): PlannedTaskRecorder
    {
        $recorder = self::getContainer()->get(PlannedTaskRecorder::class);
        self::assertInstanceOf(PlannedTaskRecorder::class, $recorder);

        return $recorder;
    }

    private function recordOf(PlannedTask $task): PlannedTaskRun
    {
        $this->entityManager->clear();
        $runs = self::getContainer()->get(PlannedTaskRunRepository::class);
        self::assertInstanceOf(PlannedTaskRunRepository::class, $runs);
        $record = $runs->findAllByTask()[$task->value] ?? null;
        self::assertNotNull($record);

        return $record;
    }

    private function abortingRefreshRunner(MockClock $clock): RefreshRunner
    {
        $subscriber = new User('tick-abort-fixture@example.com', $clock->now());
        $this->entityManager->persist($subscriber);

        $feed = new Feed('https://one.example.com/feed');
        $feed->scheduleNextFetchAt($clock->now()->modify('-1 hour'));
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($subscriber, $feed, $clock->now()));
        $this->entityManager->flush();

        $passes = new StubPassFetcher($clock);
        $passes->willReturn(
            $feed->getUrl(),
            FetchResponseModel::fetched(
                $feed->getUrl(),
                false,
                /** @lang TEXT */ '<?xml version="1.0"?><rss version="2.0"><channel><title>F</title>'
                    . '<item><title>Post</title><link>https://one.example.com/p</link><guid>g-1</guid></item>'
                    . '</channel></rss>',
                null,
                null,
            ),
        );

        $failingEntityManager = new FlushFailingEntityManager(
            $this->entityManager,
            thrown: DuplicateKeyViolation::exception(),
        );

        return RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->flushingThrough($failingEntityManager)
            ->build($passes, new StubFeedFetcher());
    }

    /** @param array<string, MaintenanceSweepInterface> $sweeps */
    private function tickOver(
        RefreshRunner $refreshRunner,
        array $sweeps,
        ClockInterface $clock,
        PlannedTaskActivity $activity = new PlannedTaskActivity([]),
        int $windowSeconds = self::TICK_WINDOW_SECONDS,
    ): MaintenanceTick {
        return new MaintenanceTick(
            new RefreshCatchUp($refreshRunner, $this->entityManager, $clock),
            $sweeps,
            new LokiSpoolShipper(
                new LokiClient(new MockHttpClient(), new StubLokiEndpoint()),
                sys_get_temp_dir() . '/loki-tick-' . bin2hex(random_bytes(4)),
            ),
            $clock,
            new ManagerReopener($this->registry()),
            $this->recorder(),
            $activity,
            $windowSeconds,
        );
    }

    public function testATickWithALongWindowRunsAFurtherPassForTheFeedsOnePassLeft(): void
    {
        $clock = new MockClock('2026-10-11 12:00:00', 'UTC');
        $passes = $this->seedDueFeeds(51, $clock);

        $report = $this->runTickFetchingThrough($passes, $clock, 150);

        self::assertCount(51, $passes->fetchedUrls());
        self::assertSame(RefreshReportModel::STATUS_COMPLETED, $report->refresh->status);
        self::assertSame(51, $report->refresh->total);
        self::assertSame(0, $report->refresh->remaining);
        $this->entityManager->clear();
        $feeds = $this->entityManager->getRepository(Feed::class)->findBy(['url' => $passes->fetchedUrls()]);
        self::assertSame(51, $this->entityManager->getRepository(Entry::class)->count(['feed' => $feeds]));
    }

    public function testATickWithTheDefaultWindowKeepsToOnePass(): void
    {
        $clock = new MockClock('2026-10-11 12:00:00', 'UTC');
        $passes = $this->seedDueFeeds(51, $clock);

        $report = $this->runTickFetchingThrough($passes, $clock, self::TICK_WINDOW_SECONDS);

        self::assertCount(50, $passes->fetchedUrls());
        self::assertSame(RefreshReportModel::STATUS_PARTIAL, $report->refresh->status);
        self::assertSame(1, $report->refresh->remaining);
    }

    public function testTheRefreshStopsCatchingUpAtHalfTheWindow(): void
    {
        $clock = new MockClock('2026-10-11 12:00:00', 'UTC');
        $passes = $this->seedDueFeeds(101, $clock);
        // 50 feeds are 7 waves of 8, so passes start at 0 s and 7 s (7 + 20 <= 30) and not at 14 s.
        $passes->secondsPerFetch = 1;

        $report = $this->runTickFetchingThrough($passes, $clock, 60);

        self::assertCount(100, $passes->fetchedUrls());
        self::assertSame(RefreshReportModel::STATUS_PARTIAL, $report->refresh->status);
        self::assertSame(1, $report->refresh->remaining);
    }

    private function seedDueFeeds(int $feedCount, MockClock $clock): StubPassFetcher
    {
        $now = $clock->now();
        $subscriber = new User('tick-catch-up@example.com', $now);
        $this->entityManager->persist($subscriber);
        $passes = new StubPassFetcher($clock);
        for ($index = 1; $index <= $feedCount; ++$index) {
            $feed = new Feed('https://catch-up.example.com/feed-' . $index);
            $feed->scheduleNextFetchAt($now->modify('-1 hour'));
            $this->entityManager->persist($feed);
            $this->entityManager->persist(new Subscription($subscriber, $feed, $now));
            $passes->willReturnBody($feed->getUrl(), self::feedBodyWithOnePost($index));
        }
        $this->entityManager->flush();

        return $passes;
    }

    private static function feedBodyWithOnePost(int $feedNumber): string
    {
        return \sprintf(
            /** @lang TEXT */
            '<?xml version="1.0"?><rss version="2.0"><channel><title>F</title><item>'
                . '<guid isPermaLink="false">post-%1$d</guid>'
                . '<link>https://catch-up.example.com/feed-%1$d/post</link></item></channel></rss>',
            $feedNumber,
        );
    }

    private function runTickFetchingThrough(
        StubPassFetcher $passes,
        MockClock $clock,
        int $windowSeconds,
    ): MaintenanceTickReportModel {
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build($passes, new StubFeedFetcher());

        return $this->tickOver($refreshRunner, [], $clock, windowSeconds: $windowSeconds)->run();
    }

    public function testCardsTheQueuedLinkPostsInTheSpareWindowOfATickWhoseRefreshTakesNoTime(): void
    {
        $this->assertLinkCardSweepOfATickWhoseRefreshTakes(0, new LinkCardSweepReportModel(1, 1), 1);
    }

    public function testLeavesTheLinkPostsQueuedWhenTheRefreshSpentTheWindow(): void
    {
        $this->assertLinkCardSweepOfATickWhoseRefreshTakes(18, LinkCardSweepReportModel::outOfTime(), 0);
    }

    public function testAsksForProfilePicturesInTheSpareWindowOfATickWhoseRefreshTakesNoTime(): void
    {
        self::assertSame(1, $this->profilePicturesCheckedByATickWhoseRefreshTakes(0));
    }

    public function testLeavesProfilePicturesForLaterWhenTheRefreshSpentTheWindow(): void
    {
        self::assertSame(0, $this->profilePicturesCheckedByATickWhoseRefreshTakes(18));
    }

    private function profilePicturesCheckedByATickWhoseRefreshTakes(int $refreshSeconds): int
    {
        $clock = new MockClock('2026-10-11 12:00:00', 'UTC');
        $now = $clock->now();
        $subscriber = new User('tick-profile-pictures@example.com', $now);
        $this->entityManager->persist($subscriber);
        $feed = new Feed('https://one.example.com/feed');
        $feed->scheduleNextFetchAt($now->modify('-1 hour'));
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($subscriber, $feed, $now));
        $profileFeed = new Feed('https://bsky.app/profile/tick.bsky.social/rss');
        $profileFeed->scheduleNextFetchAt($now->modify('+1 hour'));
        $this->entityManager->persist($profileFeed);
        $this->entityManager->persist(new Subscription($subscriber, $profileFeed, $now));
        $this->entityManager->flush();
        $passes = new StubPassFetcher($clock);
        $passes->secondsPerFetch = $refreshSeconds;
        $passes->willReturnBody(
            'https://one.example.com/feed',
            /** @lang TEXT */ '<?xml version="1.0"?><rss version="2.0"><channel><title>F</title></channel></rss>',
        );
        $appView = new StubFeedFetcher();
        $appView->willReturnBody(
            'https://public.api.bsky.app/xrpc/app.bsky.actor.getProfiles?actors=tick.bsky.social',
            '{"profiles":[]}',
        );
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build($passes, $appView);

        $report = $this->tickAround(
            new MaintenanceTickOverrides($refreshRunner, $clock, self::TICK_WINDOW_SECONDS, appViewFetcher: $appView),
        )->run();

        return self::reportOf($report, 'profileImages', ProfileImageSweepReportModel::class)->checked;
    }

    public function testMovesHiddenProfilesInTheSpareWindowOfATickWhoseRefreshTakesNoTime(): void
    {
        self::assertSame(1, $this->hiddenProfilesStartedByATickWhoseRefreshTakes(0));
    }

    public function testLeavesHiddenProfilesForLaterWhenTheRefreshSpentTheWindow(): void
    {
        self::assertSame(0, $this->hiddenProfilesStartedByATickWhoseRefreshTakes(18));
    }

    private function hiddenProfilesStartedByATickWhoseRefreshTakes(int $refreshSeconds): int
    {
        $clock = new MockClock('2026-10-11 12:00:00', 'UTC');
        $now = $clock->now();
        $subscriber = new User('tick-hidden-profiles@example.com', $now);
        $this->entityManager->persist($subscriber);
        $this->entityManager->flush();
        $this->entityManager->persist(SocialAccounts::blueskyOf($subscriber));
        $feed = new Feed('https://one.example.com/feed');
        $feed->scheduleNextFetchAt($now->modify('-1 hour'));
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($subscriber, $feed, $now));
        $refused = new Feed('https://bsky.app/profile/did:plc:rusty/rss');
        $refused->recordFailedFetch($now, 'https://bsky.app/profile/did:plc:rusty/rss: HTTP 403', 60);
        $refused->scheduleNextFetchAt($now->modify('+1 hour'));
        $this->entityManager->persist($refused);
        $this->entityManager->persist(new Subscription($subscriber, $refused, $now));
        $this->entityManager->flush();
        $hiddenProfiles = self::getContainer()->get(StubHiddenProfiles::class);
        self::assertInstanceOf(StubHiddenProfiles::class, $hiddenProfiles);
        $hiddenProfiles->hide(new HiddenProfileModel('did:plc:rusty', 'Rusty'));
        $passes = new StubPassFetcher($clock);
        $passes->secondsPerFetch = $refreshSeconds;
        $passes->willReturnBody(
            'https://one.example.com/feed',
            /** @lang TEXT */ '<?xml version="1.0"?><rss version="2.0"><channel><title>F</title></channel></rss>',
        );
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build($passes, new StubFeedFetcher());

        $report = $this->tickAround(
            new MaintenanceTickOverrides($refreshRunner, $clock, self::TICK_WINDOW_SECONDS),
        )->run();

        return self::reportOf($report, 'hiddenProfiles', HiddenProfileSwitchReportModel::class)->started;
    }

    private function assertLinkCardSweepOfATickWhoseRefreshTakes(
        int $refreshSeconds,
        LinkCardSweepReportModel $expectedSweep,
        int $expectedPageFetches,
    ): void {
        $clock = new MockClock('2026-10-11 12:00:00', 'UTC');
        $this->queueLinkPost($clock);
        $pages = ShareLinkCardsWiring::titledPages();
        $linkCardSweep = LinkCardSweepWiring::build($this->entityManager, $pages, $clock);
        $passes = new StubPassFetcher($clock);
        $passes->secondsPerFetch = $refreshSeconds;
        $passes->willReturnBody(
            'https://one.example.com/feed',
            /** @lang TEXT */ '<?xml version="1.0"?><rss version="2.0"><channel><title>F</title></channel></rss>',
        );
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build($passes, new StubFeedFetcher());

        $report = $this->tickAround(
            new MaintenanceTickOverrides(
                $refreshRunner,
                $clock,
                self::TICK_WINDOW_SECONDS,
                linkCardSweep: $linkCardSweep,
            ),
        )->run();

        self::assertFalse($report->refresh->isAborted());
        self::assertEquals($expectedSweep, $report->sweeps->reports['linkCards']);
        self::assertSame($expectedPageFetches, $pages->getRequestsCount());
    }

    private function queueLinkPost(MockClock $clock): void
    {
        $now = $clock->now();
        $subscriber = new User('tick-link-cards-fixture@example.com', $now);
        $this->entityManager->persist($subscriber);
        $feed = new Feed('https://one.example.com/feed');
        $feed->scheduleNextFetchAt($now->modify('-1 hour'));
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($subscriber, $feed, $now));
        QueuedLinkPosts::persist(
            $this->entityManager,
            $feed,
            'link-post',
            '<p>https://example.com/1</p>',
            $now->modify('-1 minute'),
        );
    }

    public function testRebuildsTheDueTrendingWindows(): void
    {
        $clock = new MockClock('2026-10-11 12:00:00', 'UTC');
        $now = $clock->now();
        $subscriber = new User('tick-trending@example.com', $now);
        $subscriber->setLastLoginAt($now);
        $this->entityManager->persist($subscriber);
        $feed = new Feed('https://one.example.com/feed');
        $feed->scheduleNextFetchAt($now->modify('-1 hour'));
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($subscriber, $feed, $now));
        $this->entityManager->flush();
        $passes = new StubPassFetcher($clock);
        $passes->willReturnBody(
            'https://one.example.com/feed',
            /** @lang TEXT */ '<?xml version="1.0"?><rss version="2.0"><channel><title>F</title></channel></rss>',
        );
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build($passes, new StubFeedFetcher());

        $report = $this->tickAround(
            new MaintenanceTickOverrides($refreshRunner, $clock, self::TRENDING_FIRST_BUILDS_SECONDS),
        )->run();

        self::assertCount(2, self::reportOf($report, 'trending', TrendingRebuildReportModel::class)->builds);
    }

    public function testSweepsMembershipsThenSyncsPrivateFeedsThenRebuildsTrending(): void
    {
        $clock = new TickingClock(new \DateTimeImmutable('2031-10-11 12:00:00', new \DateTimeZone('UTC')), 1);
        $owner = new User('tick-order@example.com', new \DateTimeImmutable('2026-01-01 00:00:00'));
        $feed = new Feed('https://order.example.com/feed');
        $feed->scheduleNextFetchAt(new \DateTimeImmutable('2032-01-01 00:00:00'));
        $owner->approve($clock->now());
        $owner->setLastLoginAt($clock->now());
        $this->entityManager->persist($owner);
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($owner, $feed, $clock->now()));
        $this->entityManager->persist(new SavedSearch($owner, 'climate', false));
        $this->entityManager->flush();
        $this->entityManager->persist(new Entry(
            $feed,
            'order-1',
            'https://order.example.com/1',
            'Title',
            new \DateTimeImmutable('2031-10-11 00:00:00'),
            new \DateTimeImmutable('2031-10-11 00:00:00'),
        ));
        $this->entityManager->persist(SocialAccounts::blueskyOf($owner));
        $this->entityManager->flush();
        $stamps = new StageStamps();
        $refreshRunner = RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
            ->build(new StubPassFetcher(), new StubFeedFetcher());

        $this->tickAround(new MaintenanceTickOverrides(
            $refreshRunner,
            $clock,
            100_000,
            matcher: new ClockStampingMatcher($stamps, $clock),
            network: new ClockStampingCandidates($stamps, $clock),
        ))->run();

        $builtAt = $this->entityManager->getConnection()->fetchOne('SELECT MIN(built_at) FROM trending_snapshot');
        self::assertIsString($builtAt);
        self::assertSame(['memberships', 'sync'], $stamps->stages());
        self::assertLessThan($stamps->at('sync'), $stamps->at('memberships'));
        self::assertLessThan(new \DateTimeImmutable($builtAt, new \DateTimeZone('UTC')), $stamps->at('sync'));
    }

    public function testTheTickRunsStoryAiTasksAfterTheTrendingBuild(): void
    {
        $clock = new TickingClock(new \DateTimeImmutable('2031-10-11 12:00:00', new \DateTimeZone('UTC')), 1);

        $report = $this->tickAround(new MaintenanceTickOverrides(
            RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $clock)
                ->build(new StubPassFetcher(), new StubFeedFetcher()),
            $clock,
            100_000,
        ))->run();

        $sweeps = array_keys($report->sweeps->reports);
        self::assertContains('storyAi', $sweeps);
        self::assertLessThan(array_search('storyAi', $sweeps, true), array_search('trending', $sweeps, true));
    }

    private function tickAround(MaintenanceTickOverrides $overrides): MaintenanceTick
    {
        $clock = $overrides->clock;
        $sendDueDigests = self::getContainer()->get(SendDueDigests::class);
        self::assertInstanceOf(SendDueDigests::class, $sendDueDigests);
        $forYouSweep = self::getContainer()->get(ForYouSweep::class);
        self::assertInstanceOf(ForYouSweep::class, $forYouSweep);
        $transcriptSweep = self::getContainer()->get(TranscriptSweep::class);
        self::assertInstanceOf(TranscriptSweep::class, $transcriptSweep);
        $epubExportSweep = self::getContainer()->get(EpubExportSweep::class);
        self::assertInstanceOf(EpubExportSweep::class, $epubExportSweep);
        $imageVerificationSweep = ImageVerificationSweepWiring::build(
            self::getContainer(),
            $this->entityManager,
            new StubGuardedImageDownloader(),
            $clock,
        );

        $storyAiSweep = self::getContainer()->get(StoryAiSweep::class);
        self::assertInstanceOf(StoryAiSweep::class, $storyAiSweep);

        return new MaintenanceTick(
            new RefreshCatchUp($overrides->refreshRunner, $this->entityManager, $clock),
            self::inDeclaredOrder([
                new StoryAiTickSweep($storyAiSweep),
                new TrendingTickSweep(TrendingWiring::rebuild($this->entityManager, $this->registry(), $clock)),
                new PrivateFeedSyncTickSweep(
                    PrivateFeedSyncWiring::sweep(
                        self::getContainer(),
                        $this->entityManager,
                        $clock,
                        $overrides->network ?? new StubSocialCandidates(
                            new SocialNetworkUnreachableException('no network in this test'),
                        ),
                    ),
                    $clock,
                ),
                new SavedSearchMembershipsTickSweep(
                    MembershipSweepFactory::fromContainer(
                        self::getContainer(),
                        $this->entityManager,
                        $overrides->matcher ?? new RecordingSavedSearchMatcher(),
                        $clock,
                    ),
                    $clock,
                ),
                new HiddenProfilesTickSweep($this->hiddenProfileSwitchSweep(), $clock),
                new ProfileImagesTickSweep(
                    $this->profileImageSweep($overrides->appViewFetcher ?? self::unreachableAppView(), $clock),
                    $clock,
                ),
                new TranscriptsTickSweep($transcriptSweep, $clock),
                new EpubExportsTickSweep($epubExportSweep),
                new LinkCardsTickSweep(
                    $overrides->linkCardSweep
                        ?? LinkCardSweepWiring::build($this->entityManager, new MockHttpClient(), $clock),
                    $clock,
                ),
                new LinkResolutionsTickSweep(
                    LinkResolutionSweepWiring::build(self::getContainer(), new LinkLandingWiring(), $clock),
                    $clock,
                ),
                new ImageVerificationTickSweep($imageVerificationSweep, $clock),
                new DigestsTickSweep($sendDueDigests),
                new RecommendationsTickSweep($forYouSweep),
            ]),
            new LokiSpoolShipper(
                new LokiClient(new MockHttpClient(), new StubLokiEndpoint()),
                sys_get_temp_dir() . '/loki-tick-' . bin2hex(random_bytes(4)),
            ),
            $clock,
            new ManagerReopener($this->registry()),
            $this->recorder(),
            new PlannedTaskActivity([]),
            $overrides->windowSeconds,
        );
    }

    /**
     * Ordered and keyed the way the container's tagged iterator hands them to the tick, so a swapped priority fails.
     *
     * @param list<MaintenanceSweepInterface> $sweeps
     *
     * @return array<string, MaintenanceSweepInterface>
     */
    private static function inDeclaredOrder(array $sweeps): array
    {
        usort(
            $sweeps,
            static fn (MaintenanceSweepInterface $left, MaintenanceSweepInterface $right): int
                => TaggedItemOf::priority($right::class) <=> TaggedItemOf::priority($left::class),
        );
        $keyed = [];
        foreach ($sweeps as $sweep) {
            $keyed[TaggedItemOf::index($sweep::class)] = $sweep;
        }

        return $keyed;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function reportOf(MaintenanceTickReportModel $report, string $sweep, string $class): object
    {
        $sweepReport = $report->sweeps->reports[$sweep];
        self::assertInstanceOf($class, $sweepReport);

        return $sweepReport;
    }

    private function hiddenProfileSwitchSweep(): HiddenProfileSwitchSweep
    {
        $switches = self::getContainer()->get(HiddenProfileSwitchSweep::class);
        self::assertInstanceOf(HiddenProfileSwitchSweep::class, $switches);

        return $switches;
    }

    private function profileImageSweep(StubFeedFetcher $fetcher, ClockInterface $clock): ProfileImageSweep
    {
        $feeds = $this->entityManager->getRepository(Feed::class);
        self::assertInstanceOf(FeedRepository::class, $feeds);

        return new ProfileImageSweep(
            [new BlueskyProfilePictures(
                $feeds,
                new AppViewClient($fetcher, new HostThrottle(new ArrayAdapter(clock: $clock), $clock)),
                new NullLogger(),
                new ProfileVisibilityCache(new ArrayAdapter()),
            )],
            $this->entityManager,
            new NaiveUtcClock($clock),
        );
    }

    private static function unreachableAppView(): StubFeedFetcher
    {
        $fetcher = new StubFeedFetcher();
        $fetcher->willThrowForEverythingElse(new FeedUnreachableException('no AppView in this test'));

        return $fetcher;
    }
}
