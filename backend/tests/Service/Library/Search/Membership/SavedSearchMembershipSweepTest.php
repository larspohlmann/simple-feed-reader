<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search\Membership;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\User;
use App\Repository\SavedSearchEntryMembershipRepository;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Membership\MarkGroupWalker;
use App\Service\Library\Search\Membership\Model\SweepBudgetModel;
use App\Service\Library\Search\Membership\SavedSearchMatcher\SavedSearchMatcherInterface;
use App\Service\Library\Search\Membership\SavedSearchMembershipSweep;
use App\Service\Library\Search\Membership\SavedSearchMembershipWriter\SavedSearchMembershipWriterInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\MembershipSweepFactory;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\RecordingSavedSearchMatcher;
use App\Tests\Support\StoredMark;
use App\Tests\Support\TickingClock;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

final class SavedSearchMembershipSweepTest extends DbTestCase
{
    private const string NOW = '2026-09-22T10:00:00';

    private User $user;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('sweep@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);
        $this->feed = new Feed('https://example.com/feed.xml');
        $this->entityManager->persist($this->feed);
        $this->entityManager->flush();
    }

    public function testMatchesEverySettledEntryInsertsTheRowsAndAdvancesTheMark(): void
    {
        $search = $this->search('climate');
        $hit = $this->entry('a');
        $miss = $this->entry('b');
        $matcher = new RecordingSavedSearchMatcher([$search->requireId() => [$hit->requireId()]]);

        $report = $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(10));

        self::assertSame(
            ['searchesSwept' => 1, 'entriesScanned' => 2, 'matchesInserted' => 1, 'caughtUp' => true],
            $report->toLogContext(),
        );
        self::assertSame([[$hit->getId(), $miss->getId()]], array_column($matcher->calls, 'candidates'));
        self::assertSame($miss->getId(), $this->markOf($search));
        self::assertSame([$hit->getId()], $this->memberEntryIds($search));
    }

    public function testAnEntryYoungerThanTheSettleDelayWaitsForTheNextRun(): void
    {
        $search = $this->search('climate');
        $settled = $this->entry('a', createdAt: '2026-09-22T09:58:59');
        $young = $this->entry('b', createdAt: '2026-09-22T09:59:01');
        $matcher = new RecordingSavedSearchMatcher();

        $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(10));

        self::assertSame([[$settled->getId()]], array_column($matcher->calls, 'candidates'));
        self::assertSame($settled->getId(), $this->markOf($search));
        self::assertLessThan($young->getId(), $this->markOf($search));
    }

    public function testSearchesAtTheSameMarkAreAskedTogetherInOneCall(): void
    {
        $first = $this->search('climate');
        $second = $this->search('rocket');
        $this->entry('a');
        $matcher = new RecordingSavedSearchMatcher();

        $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(10));

        self::assertCount(1, $matcher->calls);
        self::assertSame([$first->getId(), $second->getId()], $matcher->calls[0]['searchIds']);
    }

    public function testAGroupWalksToTheNextMarkThenJoinsThatGroup(): void
    {
        $behind = $this->search('climate');
        $ahead = $this->search('rocket');
        $first = $this->entry('a');
        $second = $this->entry('b');
        $third = $this->entry('c');
        $ahead->advanceMatchedUpTo($second->requireId());
        $this->entityManager->flush();
        $matcher = new RecordingSavedSearchMatcher();

        $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(10));

        self::assertSame([
            ['searchIds' => [$behind->getId()], 'candidates' => [$first->getId(), $second->getId()]],
            ['searchIds' => [$behind->getId(), $ahead->getId()], 'candidates' => [$third->getId()]],
        ], $matcher->calls);
        self::assertSame($third->getId(), $this->markOf($behind));
        self::assertSame($third->getId(), $this->markOf($ahead));
    }

    public function testASpentBudgetStopsBetweenChunksAndTheNextRunResumesAtTheMark(): void
    {
        $search = $this->search('climate');
        $ids = array_map(
            static fn (Entry $entry): int => $entry->requireId(),
            $this->entries(MarkGroupWalker::CHUNK + 1),
        );
        // Every reading moves the clock 6 s: the deadline is read once, then
        // once per chunk, so a 10 s budget allows exactly one chunk.
        $clock = new TickingClock(new \DateTimeImmutable(self::NOW), 6);
        $matcher = new RecordingSavedSearchMatcher();

        $first = $this->sweep($matcher, $clock)->sweep(SweepBudgetModel::seconds(10));

        self::assertFalse($first->caughtUp);
        self::assertSame(MarkGroupWalker::CHUNK, $first->entriesScanned);
        self::assertSame($ids[MarkGroupWalker::CHUNK - 1], $this->markOf($search));

        $second = $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(10));

        self::assertTrue($second->caughtUp);
        self::assertSame(1, $second->entriesScanned);
        self::assertSame(array_last($ids), $this->markOf($search));
    }

    public function testEntriesScannedSumsAcrossEveryChunkInOneRun(): void
    {
        $this->search('climate');
        $this->entries(MarkGroupWalker::CHUNK + 1);
        $matcher = new RecordingSavedSearchMatcher();

        $report = $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(1000));

        self::assertTrue($report->caughtUp);
        self::assertCount(2, $matcher->calls);
        self::assertSame(MarkGroupWalker::CHUNK + 1, $report->entriesScanned);
    }

    public function testMatchesInsertedSumsAcrossEveryMemberOfTheGroup(): void
    {
        $first = $this->search('climate');
        $second = $this->search('rocket');
        $hitForFirst = $this->entry('a');
        $firstHitForSecond = $this->entry('b');
        $secondHitForSecond = $this->entry('c');
        $matcher = new RecordingSavedSearchMatcher([
            $first->requireId() => [$hitForFirst->requireId()],
            $second->requireId() => [$firstHitForSecond->requireId(), $secondHitForSecond->requireId()],
        ]);

        $report = $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(10));

        self::assertSame(3, $report->matchesInserted);
    }

    public function testABudgetExhaustedExactlyAtTheDeadlineStopsBeforeTheChunk(): void
    {
        $search = $this->search('climate');
        $this->entry('a');
        $this->entry('b');
        // The ceiling read (elapsed 0s) and the deadline read (elapsed 6s) set
        // the deadline at start+12s; the first in-loop reading (elapsed 12s)
        // lands exactly on it, so a 6 s budget must stop before any chunk runs.
        $clock = new TickingClock(new \DateTimeImmutable(self::NOW), 6);
        $matcher = new RecordingSavedSearchMatcher();

        $report = $this->sweep($matcher, $clock)->sweep(SweepBudgetModel::seconds(6));

        self::assertFalse($report->caughtUp);
        self::assertTrue($report->stoppedForTime);
        self::assertSame(RunVerdict::OutOfTime, $report->runVerdict());
        self::assertSame([], $matcher->calls);
        self::assertSame(0, $report->entriesScanned);
        self::assertSame(0, $this->markOf($search));
    }

    public function testAnUnavailableEngineLeavesTheMarkAloneInsertsNothingAndWarnsOnce(): void
    {
        $search = $this->search('climate');
        $this->entry('a');
        $failure = new SearchEngineUnavailableException('down');
        $matcher = new RecordingSavedSearchMatcher([], $failure);
        $logger = new RecordingLogger();

        $report = $this->sweep($matcher, logger: $logger)->sweep(SweepBudgetModel::seconds(10));

        self::assertFalse($report->caughtUp);
        self::assertFalse($report->stoppedForTime);
        self::assertSame(RunVerdict::Failed, $report->runVerdict());
        self::assertSame(0, $report->matchesInserted);
        self::assertSame(0, $this->markOf($search));
        self::assertSame([], $this->memberEntryIds($search));
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame(['exception' => $failure], $logger->records[0]['context']);
    }

    public function testAFailureAfterTheInsertRollsBackTheRowsKeepsTheMarkAndStopsTheRun(): void
    {
        $search = $this->search('climate');
        $hit = $this->entry('a');
        $matcher = new RecordingSavedSearchMatcher([$search->requireId() => [$hit->requireId()]]);
        $realWriter = self::getContainer()->get(SavedSearchEntryMembershipRepository::class);
        self::assertInstanceOf(SavedSearchMembershipWriterInterface::class, $realWriter);
        $failingAfterInsert = new class ($realWriter) implements SavedSearchMembershipWriterInterface {
            public function __construct(private readonly SavedSearchMembershipWriterInterface $inner)
            {
            }

            public function insertMissing(array $entryIdsBySavedSearchId, \DateTimeImmutable $matchedAt): int
            {
                $this->inner->insertMissing($entryIdsBySavedSearchId, $matchedAt);

                throw new \RuntimeException('simulated failure after the insert');
            }
        };
        $logger = new RecordingLogger();

        $report = $this->sweep($matcher, memberships: $failingAfterInsert, logger: $logger)
            ->sweep(SweepBudgetModel::seconds(10));

        self::assertFalse($report->caughtUp);
        self::assertSame(0, $report->matchesInserted);
        self::assertSame(0, $this->markOf($search));
        self::assertSame([], $this->memberEntryIds($search));
        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        $logged = $logger->records[0]['context']['exception'] ?? null;
        self::assertInstanceOf(\RuntimeException::class, $logged);
        self::assertSame('simulated failure after the insert', $logged->getMessage());
    }

    public function testASecondRunOverTheSameChunkInsertsNothingAndDoesNotFail(): void
    {
        $search = $this->search('climate');
        $hit = $this->entry('a');
        $matcher = new RecordingSavedSearchMatcher([$search->requireId() => [$hit->requireId()]]);
        $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(10));
        $this->entityManager->getConnection()->executeStatement('UPDATE saved_search SET matched_up_to_entry_id = 0');

        $report = $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(10));

        self::assertTrue($report->caughtUp);
        self::assertSame(0, $report->matchesInserted);
        self::assertSame([$hit->getId()], $this->memberEntryIds($search));
    }

    public function testSweepOneWalksOnlyThatSearch(): void
    {
        $only = $this->search('climate');
        $other = $this->search('rocket');
        $this->entry('a');
        $matcher = new RecordingSavedSearchMatcher();

        $report = $this->sweep($matcher)->sweepOne($only, SweepBudgetModel::seconds(8));

        self::assertSame(1, $report->searchesSwept);
        self::assertSame([[$only->getId()]], array_column($matcher->calls, 'searchIds'));
        self::assertSame(0, $this->markOf($other));
    }

    public function testSweepOneAlreadyAtTheCeilingDoesNothing(): void
    {
        $search = $this->search('climate');
        $entry = $this->entry('a');
        $search->advanceMatchedUpTo($entry->requireId());
        $this->entityManager->flush();
        $matcher = new RecordingSavedSearchMatcher();

        $report = $this->sweep($matcher)->sweepOne($search, SweepBudgetModel::seconds(8));

        self::assertSame(0, $report->searchesSwept);
        self::assertSame([], $matcher->calls);
        self::assertTrue($report->caughtUp);
        self::assertSame($entry->getId(), $this->markOf($search));
    }

    public function testNothingToDoIsOneQueryAndACaughtUpReport(): void
    {
        $matcher = new RecordingSavedSearchMatcher();

        $report = $this->sweep($matcher)->sweep(SweepBudgetModel::seconds(10));

        self::assertTrue($report->caughtUp);
        self::assertSame([], $matcher->calls);
    }

    private function sweep(
        SavedSearchMatcherInterface $matcher,
        ?ClockInterface $clock = null,
        ?SavedSearchMembershipWriterInterface $memberships = null,
        ?RecordingLogger $logger = null,
    ): SavedSearchMembershipSweep {
        return MembershipSweepFactory::fromContainer(
            self::getContainer(),
            $this->entityManager,
            $matcher,
            $clock ?? new MockClock(self::NOW),
            $logger,
            $memberships,
        );
    }

    private function search(string $term): SavedSearch
    {
        $search = new SavedSearch($this->user, $term, false);
        $this->entityManager->persist($search);
        $this->entityManager->flush();

        return $search;
    }

    private function entry(string $guid, string $createdAt = '2026-09-22T09:00:00'): Entry
    {
        $entry = $this->unsavedEntry($guid, $createdAt);
        $this->entityManager->flush();

        return $entry;
    }

    /** @return list<Entry> */
    private function entries(int $count): array
    {
        $entries = [];
        for ($index = 0; $index < $count; $index++) {
            $entries[] = $this->unsavedEntry('e' . $index);
        }
        $this->entityManager->flush();

        return $entries;
    }

    private function unsavedEntry(string $guid, string $createdAt = '2026-09-22T09:00:00'): Entry
    {
        $entry = new Entry(
            $this->feed,
            $guid,
            'https://example.com/' . $guid,
            'Title ' . $guid,
            new \DateTimeImmutable($createdAt),
            new \DateTimeImmutable('2026-07-10T00:00:00Z'),
        );
        $this->entityManager->persist($entry);

        return $entry;
    }

    private function markOf(SavedSearch $search): int
    {
        return StoredMark::of($this->entityManager, $search);
    }

    /** @return list<int> */
    private function memberEntryIds(SavedSearch $search): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT entry_id FROM saved_search_entry WHERE saved_search_id = ? ORDER BY entry_id',
            [$search->getId()],
        );

        return array_map(intval(...), $ids);
    }
}
