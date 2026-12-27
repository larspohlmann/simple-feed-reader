<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Entity\Entry;
use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Entity\Feed;
use App\Entity\RecommendationSettings;
use App\Enum\ShareEnrichmentKind;
use App\Enum\TrendingWindow;
use App\Repository\CollapseScope;
use App\Repository\EntryAliases;
use App\Repository\EntryCopyRepository;
use App\Repository\EntryDuplicateAttacher;
use App\Repository\EntryListRepository;
use App\Repository\EntryQuery;
use App\Repository\EntryRepository;
use App\Repository\EpubExportArticleRepository;
use App\Repository\EpubExportRepository;
use App\Repository\RecommendationCandidateRepository;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleDigestRepository;
use App\Repository\ShareEnrichmentRepository;
use App\Repository\TrendingStoryRepository;
use App\Repository\YourStreamSourceRepository;
use App\Service\Curation\Trending\Model\StoryTitleCutoffsModel;
use App\Service\Curation\Trending\SnapshotBuilder\TrendingSnapshotBuilder;
use App\Service\Curation\Trending\StoryTitleTask;
use App\Service\Curation\Trending\TrendingDayTick;
use App\Service\Curation\YourStream\InterestArticles;
use App\Service\Curation\YourStream\YourStreamBackground;
use App\Service\Curation\YourStream\YourStreamSweep;
use App\Service\Curation\YourStream\YourStreamWordBuilder\YourStreamWordBuilder;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;
use App\Service\Library\Label\DigestSource\LabelDigestSource;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Search\Membership\MarkGroupWalker;
use App\Service\Library\Search\Membership\SettledCeiling;
use App\Service\Operations\Maintenance\MaintenanceSweep\SavedSearchMembershipsTickSweep;
use App\Service\Operations\Queue\Model\QueueName;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final class BackgroundSweepScenarioTest extends PerfTestCase
{
    private const string HELD_BY_ENTRY = 'idx_saved_search_entry_entry';
    private const string STORY_MEMBER_BY_ENTRY = 'IDX_8C835665BA364942';
    private const int SWEEP_WINDOW_SECONDS = 60;
    private const int INGEST_BATCH_SIZE = 50;
    private const int EPUB_EXPORTS = 25;
    private const int EPUB_ARTICLES = 50;
    private const int COPY_KEY_CHUNK = 500;

    public function testTrendingDayBuild(): void
    {
        $this->assertTrendingBuild(TrendingWindow::Day);
    }

    public function testTrendingWeekBuild(): void
    {
        $this->assertTrendingBuild(TrendingWindow::Week);
    }

    public function testTrendingDayTick(): void
    {
        $tick = $this->service(TrendingDayTick::class);
        $userId = $this->mainUser()->requireId();
        $this->seedDayTick($userId);

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => self::assertGreaterThanOrEqual(3, $tick->tick($userId)->arrivedCount),
            new PlanPin('TrendingEntryRepository::chunkAfter', 'trending_entry_analysis', 'PRIMARY'),
            new PlanPin('TrendingStoryPlacementRepository::unplaceOutside', 'entry', 'PRIMARY'),
            new PlanPin(
                'TrendingStoryHistoryRepository::storedInWindow',
                'trending_story',
                'idx_trending_story_user_last_seen',
            ),
        );
    }

    public function testStoryTitlesDue(): void
    {
        $task = $this->service(StoryTitleTask::class);
        $user = $this->mainUser();
        $now = $this->now();
        $due = $this->service(TrendingStoryRepository::class)->findStoriesDueForTitle(
            $user->requireId(),
            new StoryTitleCutoffsModel($now, new \DateInterval('PT1H'), new \DateInterval('PT6H')),
            min(array_map(static fn (TrendingWindow $window) => $window->startBefore($now), TrendingWindow::cases())),
        );
        self::assertNotSame([], $due, 'The dataset holds no story due for a title.');

        $this->assertScenario(ScenarioKind::Background, static fn () => $task->findDueStories($user, $now));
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

    public function testForYouCandidatePool(): void
    {
        $candidates = $this->service(RecommendationCandidateRepository::class);
        $userId = $this->mainUser()->requireId();
        $since = $this->now()
            ->modify('-' . RecommendationSettings::DEFAULT_LOOKBACK_DAYS . ' days');
        $poolSize = RecommendationSettings::DEFAULT_CANDIDATE_POOL_SIZE;

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $candidates->newestPool($userId, $since, $poolSize),
            new PlanPin('RecommendationCandidateRepository::titledEntries', 'saved_search_entry', self::HELD_BY_ENTRY),
        );
    }

    public function testYourStreamCandidatesOfAChunk(): void
    {
        $sources = $this->service(YourStreamSourceRepository::class);
        $userId = $this->mainUser()->requireId();
        $userIds = [$userId, ...$this->seededIds()->findOtherUserIds($userId)];
        $chunk = $this->seededIds()->findUnreadEntryIds($userId, MarkGroupWalker::CHUNK);
        if ([] === $chunk) {
            self::fail('The dataset holds no unread entry to sweep.');
        }
        $publishedSince = $this->now()
            ->modify('-' . YourStreamSweep::PUBLISHED_WINDOW_HOURS . ' hours');

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $sources->findCandidates($userIds, $chunk, $publishedSince),
            new PlanPin(
                'YourStreamSourceRepository::findSavedSearchHolders',
                'saved_search_entry',
                self::HELD_BY_ENTRY,
            ),
        );
    }

    public function testSettledCeilingAndMembershipTick(): void
    {
        $ceiling = $this->service(SettledCeiling::class);
        $sweep = $this->service(SavedSearchMembershipsTickSweep::class);
        $deadline = $this->now()->modify('+' . self::SWEEP_WINDOW_SECONDS . ' seconds');

        $this->assertScenario(ScenarioKind::Background, static function () use ($ceiling, $sweep, $deadline): void {
            $ceiling->readSettledCeiling();
            $sweep->run($deadline);
        });
    }

    public function testLabelsOfADailyDigest(): void
    {
        $source = $this->service(LabelDigestSource::class);
        $userId = $this->mainUser()->requireId();
        $this->service(RuleDigestRepository::class)
            ->changeDigestInclusion($userId, $this->seededIds()->findLabelRuleId($userId), true);
        $since = $this->now()->modify('-1 day');

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $source->findSections($userId, $since),
            new PlanPin('RuleDigestRepository::findUnreadIdsForLabel', 'entry', 'idx_entry_fold_keys'),
        );
    }

    public function testRuleWalkStep(): void
    {
        $candidates = $this->service(RuleCandidateRepository::class);

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => self::assertNotNull($candidates->findSpanEndEntryId(0, RuleBackfill::ENTRY_SPAN)),
            new PlanPin('RuleCandidateRepository::findSpanEndEntryId', 'entry', 'PRIMARY'),
        );
    }

    public function testCopyKeysOfADigest(): void
    {
        $copies = $this->service(EntryCopyRepository::class);
        $entryIds = $this->seededIds()->findUnreadEntryIds($this->mainUser()->requireId(), self::COPY_KEY_CHUNK);

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => self::assertCount(self::COPY_KEY_CHUNK, $copies->findCopyKeysByEntry($entryIds)),
            new PlanPin('EntryCopyRepository::findCopyKeysByEntry', 'entry', 'idx_entry_fold_keys'),
        );
    }

    public function testFeatureUseChecks(): void
    {
        $wired = self::getContainer()->get('test.feature_uses');
        self::assertInstanceOf(\Traversable::class, $wired);
        $features = array_values(array_filter(
            iterator_to_array($wired, false),
            static fn (mixed $feature): bool => $feature instanceof FeatureUseInterface,
        ));
        self::assertNotSame([], $features);

        $this->assertScenario(ScenarioKind::Background, static function () use ($features): void {
            foreach ($features as $feature) {
                $feature->isInUse();
            }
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

    public function testNextEpubExport(): void
    {
        $this->seedEpubExports();
        $exports = $this->service(EpubExportRepository::class);

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => self::assertNotNull($exports->findNextUnfinished()),
        );
    }

    public function testNextEpubExportArticle(): void
    {
        $export = $this->seedEpubExports();
        $articles = $this->service(EpubExportArticleRepository::class);

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => self::assertNotNull($articles->findNextUnprepared($export)),
            new PlanPin(
                'EpubExportArticleRepository::findNextUnprepared',
                'epub_export_article',
                'uniq_epub_export_article',
            ),
        );
    }

    public function testEpubExportBacklog(): void
    {
        $this->seedEpubExports();
        $exports = $this->service(EpubExportRepository::class);

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => self::assertSame(
                self::EPUB_EXPORTS,
                $exports->findBacklog(QueueName::EpubExports)->waiting,
            ),
        );
    }

    /** One account at its limit, each export with a full book's articles; the last one is returned. */
    private function seedEpubExports(): EpubExport
    {
        $user = $this->mainUser();
        $entryIds = $this->seededIds()->findUnreadEntryIds($user->requireId(), self::EPUB_ARTICLES);
        for ($number = 0; $number < self::EPUB_EXPORTS; ++$number) {
            $export = new EpubExport($user, 'Saved', 'saved.epub', \count($entryIds), $this->now());
            $this->entityManager->persist($export);
            foreach ($entryIds as $position => $entryId) {
                $entry = $this->entityManager->getReference(Entry::class, $entryId);
                self::assertNotNull($entry);
                $this->entityManager->persist(new EpubExportArticle($export, $entry, $position));
            }
        }
        $this->entityManager->flush();

        return $export;
    }

    private function assertTrendingBuild(TrendingWindow $window): void
    {
        $builder = $this->service(TrendingSnapshotBuilder::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $builder->build($userId, $window),
            new PlanPin(
                'TrendingStoryHistoryRepository::findEarliestJoins',
                'trending_story_entry',
                self::STORY_MEMBER_BY_ENTRY,
            ),
        );
    }

    /** A day build fills the analysis store; then it is ten minutes old, and three entries arrived since. */
    private function seedDayTick(int $userId): void
    {
        $this->service(TrendingSnapshotBuilder::class)->build($userId, TrendingWindow::Day);
        $connection = $this->entityManager->getConnection();
        $now = $this->now();
        $builtAt = $now->modify('-10 minutes')->format('Y-m-d H:i:s');
        $connection->executeStatement(
            'UPDATE trending_snapshot SET built_at = ? WHERE user_id = ? AND time_window = ?',
            [$builtAt, $userId, TrendingWindow::Day->value],
        );
        $connection->executeStatement('UPDATE trending_entry_analysis SET analysed_at = ?', [$builtAt]);
        $connection->executeStatement(
            'UPDATE entry SET created_at = ? WHERE id IN (?)',
            [
                $now->modify('-5 minutes')->format('Y-m-d H:i:s'),
                $this->seededIds()->findNewestRootEntryIds($userId, TrendingWindow::Day->startBefore($now), 3),
            ],
            [ParameterType::STRING, ArrayParameterType::INTEGER],
        );
    }

    private function findFeed(int $feedId): Feed
    {
        $feed = $this->service(EntityManagerInterface::class)->find(Feed::class, $feedId);
        self::assertInstanceOf(Feed::class, $feed);

        return $feed;
    }
}
