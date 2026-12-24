<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\MutedTerm;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Enum\RecommendationEngineKind;
use App\Repository\ForYouFeedQuery;
use App\Repository\ReadingHistoryRepository;
use App\Repository\RecommendationCandidateRepository;
use App\Repository\RecommendationFeedRow;
use App\Repository\RecommendationItemRepository;
use App\Repository\TitledEntry;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\StateMarks;

final class MutedEntryCurationReadsTest extends DbTestCase
{
    use MutesEntries;

    private const string AT = '2026-11-29 12:00:00';

    private User $user;

    private Feed $feed;

    private MutedTerm $term;

    private Entry $muted;

    private Entry $starred;

    private Entry $plain;

    private int $nextPosition = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('muted-curation@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->user);
        $this->feed = $this->persistFeed('https://muted-curation.example/feed.xml');
        $this->entityManager->persist(new Subscription($this->user, $this->feed, new \DateTimeImmutable(self::AT)));
        $this->term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'election');
        $this->muted = $this->persistEntry($this->feed, 'Election A');
        $this->muteEntry($this->user, $this->muted, $this->term);
        $this->starred = $this->persistEntry($this->feed, 'Election B');
        $this->muteEntry($this->user, $this->starred, $this->term);
        $this->plain = $this->persistEntry($this->feed, 'Election C');
        $this->entityManager->flush();
    }

    public function testForYouHidesAMutedRecommendationButKeepsAStarredOne(): void
    {
        $this->star($this->starred);
        $this->recommend([$this->muted, $this->starred, $this->plain]);
        $userId = $this->user->requireId();
        $expected = $this->sorted([$this->starred, $this->plain]);

        $listed = array_map(
            static fn (RecommendationFeedRow $row): int => $row->row->entry->requireId(),
            $this->items()->listForYou(new ForYouFeedQuery($this->user, null, 50), null),
        );
        sort($listed);

        self::assertSame($expected, $listed);
        self::assertSame(2, $this->items()->countForYou($userId));
        self::assertSame(2, $this->items()->countForYouIncludingRead($userId));
    }

    public function testForYouMarkAllReadLeavesAMutedRecommendationUnreadAndMarksAnExemptOne(): void
    {
        $this->star($this->starred);
        $this->recommend([$this->muted, $this->starred, $this->plain]);

        $ids = $this->items()->unreadEntryIdsForYou(
            $this->user->requireId(),
            new \DateTimeImmutable('2026-12-31 00:00:00'),
        );
        sort($ids);

        self::assertSame($this->sorted([$this->starred, $this->plain]), $ids);
    }

    public function testThePoolLeavesAMutedEntryOutAndKeepsAMutedLabelledOne(): void
    {
        $labelled = $this->persistEntry($this->feed, 'Election D');
        $this->muteEntry($this->user, $labelled, $this->term);
        $label = new Label($this->user, 'keep');
        $this->entityManager->persist($label);
        $this->entityManager->persist(
            new EntryLabel($label, $labelled, new \DateTimeImmutable('2026-12-24T10:00:00Z')),
        );
        $this->entityManager->flush();

        $pool = $this->candidates()->newestPool(
            $this->user->requireId(),
            new \DateTimeImmutable('2026-01-01 00:00:00'),
            50,
        );

        self::assertSame(
            $this->sorted([$this->plain, $labelled]),
            $this->sortedIds($pool),
        );
    }

    public function testAResumedRunDropsAMutedCandidate(): void
    {
        $this->star($this->starred);
        $all = [$this->muted->requireId(), $this->starred->requireId(), $this->plain->requireId()];

        $resumed = $this->candidates()->forIds($this->user->requireId(), $all);

        self::assertSame($this->sorted([$this->starred, $this->plain]), $this->sortedIds($resumed));
    }

    public function testAResumedRunsSpanCountsWhatItKeeps(): void
    {
        $this->star($this->starred);
        $all = [$this->muted->requireId(), $this->starred->requireId(), $this->plain->requireId()];

        $span = $this->candidates()->span($this->user->requireId(), $all);

        self::assertSame(2, (int) $span['total']);
    }

    public function testViewedHistoryLeavesMutedEntriesOut(): void
    {
        $viewedAt = new \DateTimeImmutable('2026-11-29 11:00:00');
        foreach ([$this->muted, $this->plain] as $entry) {
            $state = new EntryState($this->user, $entry);
            $state->markViewed($viewedAt);
            $this->entityManager->persist($state);
        }
        $this->entityManager->flush();

        $viewed = (new ReadingHistoryRepository($this->entityManager))->viewed($this->user->requireId(), 10);

        self::assertSame([$this->plain->requireId()], $this->sortedIds($viewed));
    }

    /** @param list<Entry> $entries */
    private function recommend(array $entries): void
    {
        $run = new RecommendationRun($this->user, new \DateTimeImmutable('2026-11-29 09:00:00'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-11-29 09:05:00'));
        $this->entityManager->persist($run);
        foreach ($entries as $entry) {
            $this->entityManager->persist(new RecommendationItem($run, $entry, $this->nextPosition++, 'reason'));
        }
        $this->entityManager->flush();
    }

    private function star(Entry $entry): void
    {
        $this->entityManager->persist(StateMarks::markFavorite(new EntryState($this->user, $entry)));
        $this->entityManager->flush();
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private function sorted(array $entries): array
    {
        $ids = array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
        sort($ids);

        return $ids;
    }

    /**
     * @param list<TitledEntry> $titledEntries
     *
     * @return list<int>
     */
    private function sortedIds(array $titledEntries): array
    {
        $ids = array_map(static fn (TitledEntry $titled): int => $titled->entry->requireId(), $titledEntries);
        sort($ids);

        return $ids;
    }

    private function candidates(): RecommendationCandidateRepository
    {
        $repository = self::getContainer()->get(RecommendationCandidateRepository::class);
        self::assertInstanceOf(RecommendationCandidateRepository::class, $repository);

        return $repository;
    }

    private function items(): RecommendationItemRepository
    {
        $repository = $this->entityManager->getRepository(RecommendationItem::class);
        self::assertInstanceOf(RecommendationItemRepository::class, $repository);

        return $repository;
    }
}
