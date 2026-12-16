<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Summary;

use App\Entity\AiProviderSettings;
use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\RecommendationRunLog;
use App\Entity\StoryAiRun;
use App\Entity\SummaryRun;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Enum\StoryAiTask;
use App\Enum\SummarySource;
use App\Repository\RecommendationRunLogRepository;
use App\Repository\SummaryRunRepository;
use App\Service\Curation\Recommendation\Run\Support\RunLogRetention;
use App\Service\Curation\Summary\SummaryRuns;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\DbTestCase;
use App\Tests\Support\OpenedPages;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SharedLinks;
use Symfony\Component\Clock\MockClock;

final class SummaryRunsTest extends DbTestCase
{
    use SeedsUsers;

    private const string CREATED_AT = '2031-05-13 10:00:00';

    private User $owner;
    private AiProviderSettings $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('summary-runs@example.test');
        $this->connection = RecommendationRunFixtures::fromContainer(self::getContainer())
            ->seedReadyAiSettingsFor($this->owner, 'qwen3-14b');
    }

    public function testOpeningRunsKeepsEveryRunAndTrimsLogsToTheNewestRuns(): void
    {
        $entry = $this->persistedEntry();
        $storyRun = new StoryAiRun($this->owner, StoryAiTask::Title, new \DateTimeImmutable(self::CREATED_AT));
        $this->entityManager->persist($storyRun);
        $this->entityManager->persist(
            RecommendationRunLog::forStoryAiRun($storyRun, '{}', new \DateTimeImmutable(self::CREATED_AT)),
        );
        $otherAccountsRun = $this->runWithOneLogRow($this->user('summary-runs-other@example.test'), $entry);

        $openedIds = [];
        for ($index = 0; $index < RunLogRetention::RUNS + 5; $index++) {
            $run = $this->open(SummaryTarget::forEntry($entry, SummarySource::Reader));
            $this->persistLogRow($run);
            $openedIds[] = $run->requireId();
        }

        self::assertSame($openedIds, $this->runIdsOf($this->owner));
        self::assertSame(
            \array_slice($openedIds, -RunLogRetention::RUNS),
            $this->runIdsWithLogs($this->owner),
        );
        self::assertSame(
            1,
            $this->rowCount(
                'SELECT COUNT(*) FROM recommendation_run_log WHERE story_ai_run_id = ?',
                [$storyRun->requireId()],
            ),
        );
        self::assertSame(1, $this->logRowsOf($otherAccountsRun));
    }

    public function testOpeningARunStampsTheConnectionsProviderAndModel(): void
    {
        $entry = $this->persistedEntry();

        $run = $this->open(SummaryTarget::forEntry($entry, SummarySource::Original));

        $stamp = $this->entityManager->createQueryBuilder()
            ->select('run.providerUsage.providerHost AS providerHost', 'run.providerUsage.model AS model')
            ->from(SummaryRun::class, 'run')
            ->where('run.id = :id')
            ->setParameter('id', $run->requireId())
            ->getQuery()
            ->getSingleResult();
        self::assertSame(['providerHost' => 'api.example.test', 'model' => 'qwen3-14b'], $stamp);
        self::assertSame($entry, $run->getEntry());
        self::assertNull($run->getSharedLink());
    }

    public function testALinkTargetIsRememberedOnTheRun(): void
    {
        $link = SharedLinks::of(
            $this->entityManager,
            new LinkCardContent('https://example.com/summarised-run', 'Title', null, null, 'example.com'),
        );

        $run = $this->open(SummaryTarget::forLink($link));

        self::assertSame($link, $run->getSharedLink());
        self::assertNull($run->getEntry());
    }

    public function testDeletingTheSummarisedEntryKeepsTheRunWithoutIt(): void
    {
        $entry = $this->persistedEntry();
        $run = $this->open(SummaryTarget::forEntry($entry, SummarySource::Reader));

        $this->entityManager->getConnection()
            ->executeStatement('DELETE FROM entry WHERE id = ?', [$entry->requireId()]);

        self::assertSame(
            [['id' => $run->requireId(), 'entry_id' => null]],
            $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT id, entry_id FROM summary_run WHERE user_id = ?',
                [$this->owner->requireId()],
            ),
        );
    }

    public function testDeletingTheSummarisedLinkKeepsTheRunWithoutIt(): void
    {
        $link = SharedLinks::of(
            $this->entityManager,
            new LinkCardContent('https://example.com/deleted-link-run', 'Title', null, null, 'example.com'),
        );
        $run = $this->open(SummaryTarget::forLink($link));

        $this->entityManager->getConnection()
            ->executeStatement('DELETE FROM shared_link WHERE id = ?', [$link->requireId()]);

        self::assertSame(
            [['id' => $run->requireId(), 'shared_link_id' => null]],
            $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT id, shared_link_id FROM summary_run WHERE user_id = ?',
                [$this->owner->requireId()],
            ),
        );
    }

    public function testDeletingTheSummarisedPageKeepsTheRunWithoutIt(): void
    {
        $page = OpenedPages::store(
            $this->entityManager,
            $this->owner,
            'https://example.com/opened-run',
            new \DateTimeImmutable(self::CREATED_AT),
        );
        $run = $this->open(SummaryTarget::forOpenedPage($page));
        self::assertSame($page, $run->getOpenedPage());

        $this->entityManager->getConnection()
            ->executeStatement('DELETE FROM opened_page WHERE id = ?', [$page->requireId()]);

        self::assertSame(
            [['id' => $run->requireId(), 'opened_page_id' => null]],
            $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT id, opened_page_id FROM summary_run WHERE user_id = ?',
                [$this->owner->requireId()],
            ),
        );
    }

    private function runWithOneLogRow(User $owner, Entry $entry): int
    {
        $run = new SummaryRun(
            $owner,
            SummaryTarget::forEntry($entry, SummarySource::Reader),
            new \DateTimeImmutable(self::CREATED_AT),
        );
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $this->persistLogRow($run);

        return $run->requireId();
    }

    private function persistLogRow(SummaryRun $run): void
    {
        $this->entityManager->persist(
            RecommendationRunLog::forSummaryRun($run, '{}', new \DateTimeImmutable(self::CREATED_AT)),
        );
        $this->entityManager->flush();
    }

    private function persistedEntry(): Entry
    {
        $feed = new Feed('https://example.com/' . uniqid('feed-', true) . '.rss');
        $now = new \DateTimeImmutable(self::CREATED_AT);
        $entry = new Entry($feed, uniqid('guid-', true), null, 'Title', $now, $now);
        $this->entityManager->persist($feed);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /** @return list<int> */
    private function runIdsOf(User $owner): array
    {
        /** @var list<int|string> $runIds */
        $runIds = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM summary_run WHERE user_id = ? ORDER BY id',
            [$owner->requireId()],
        );

        return array_map(static fn (int|string $runId): int => (int) $runId, $runIds);
    }

    /** @return list<int> */
    private function runIdsWithLogs(User $owner): array
    {
        /** @var list<int|string> $runIds */
        $runIds = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT log.summary_run_id FROM recommendation_run_log log'
            . ' JOIN summary_run run ON run.id = log.summary_run_id WHERE run.user_id = ? ORDER BY 1',
            [$owner->requireId()],
        );

        return array_map(static fn (int|string $runId): int => (int) $runId, $runIds);
    }

    private function logRowsOf(int $runId): int
    {
        return $this->rowCount('SELECT COUNT(*) FROM recommendation_run_log WHERE summary_run_id = ?', [$runId]);
    }

    /** @param list<int> $parameters */
    private function rowCount(string $query, array $parameters): int
    {
        $count = $this->entityManager->getConnection()->fetchOne($query, $parameters);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function open(SummaryTarget $target): SummaryRun
    {
        return $this->runs()->open($this->owner, $target, $this->connection);
    }

    private function runs(): SummaryRuns
    {
        $summaryRuns = $this->entityManager->getRepository(SummaryRun::class);
        $logs = $this->entityManager->getRepository(RecommendationRunLog::class);
        self::assertInstanceOf(SummaryRunRepository::class, $summaryRuns);
        self::assertInstanceOf(RecommendationRunLogRepository::class, $logs);

        return new SummaryRuns(
            $summaryRuns,
            $logs,
            $this->entityManager,
            new NaiveUtcClock(new MockClock(self::CREATED_AT, 'UTC')),
        );
    }
}
