<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\User;
use App\Repository\RetentionRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\RecordsQueries;
use App\Tests\Support\StateMarks;
use App\Tests\Support\StoresThreads;
use App\Tests\Support\ThreadChains;
use App\Tests\Support\UserFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class RetentionRepositoryTest extends DbTestCase
{
    use NamesLabels;
    use RecordsQueries;
    use StoresThreads;

    private const string FETCHED_AT = '2026-11-07 10:00:00';

    private User $user;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->user = (new UserFactory($this->entityManager, $hasher))->create('retention@example.test');
        $this->feed = new Feed('https://example.test/feed.xml');
        $this->entityManager->persist($this->feed);
    }

    public function testAnEntryFavouritedKeptOrSharedSinceItsIdWasReadSurvivesTheDelete(): void
    {
        $plain = $this->entry('plain');
        $read = $this->entry('read');
        $favourite = $this->entry('favourite');
        $kept = $this->entry('kept');
        $shared = $this->entry('shared');
        $readIds = $this->idsOf([$plain, $read, $favourite, $kept, $shared]);
        $now = new \DateTimeImmutable(self::FETCHED_AT);
        $this->state($read)->hide($now);
        StateMarks::markFavorite($this->state($favourite));
        StateMarks::markKept($this->state($kept));
        $this->entityManager->persist(new EntryShare($this->user, $shared, $now));
        $this->entityManager->flush();

        $deleted = $this->repository()->deleteUnprotectedEntries($readIds);

        self::assertEqualsCanonicalizing([$plain->requireId(), $read->requireId()], $deleted);
        self::assertEqualsCanonicalizing(['favourite', 'kept', 'shared'], $this->remainingGuids());
    }

    public function testAnyUsersLabelProtectsTheEntry(): void
    {
        $labelled = $this->entry('labelled', '2026-11-01 10:00:00');
        $this->entry('newest');
        $entryLabel = new EntryLabel(
            $this->labelNamed($this->user, 'Work'),
            $labelled,
            new \DateTimeImmutable(self::FETCHED_AT),
        );
        $this->entityManager->persist($entryLabel);
        $this->entityManager->flush();
        $labelledId = $labelled->requireId();

        self::assertSame([[], [], []], $this->selectionsHolding($labelledId));
        self::assertSame([], $this->repository()->deleteUnprotectedEntries([$labelledId]));

        $this->entityManager->remove($entryLabel);
        $this->entityManager->flush();

        self::assertSame([[$labelledId], [$labelledId], [$labelledId]], $this->selectionsHolding($labelledId));
        self::assertSame([$labelledId], $this->repository()->deleteUnprotectedEntries([$labelledId]));
    }

    public function testMoreIdsThanOneQueryTakesAreAllDeleted(): void
    {
        $fetchedAt = new \DateTimeImmutable(self::FETCHED_AT);
        $entries = [];
        for ($index = 0; $index < 501; ++$index) {
            $entries[] = new Entry($this->feed, 'post-' . $index, null, 'Post', $fetchedAt, $fetchedAt);
            $this->entityManager->persist($entries[$index]);
        }
        $this->entityManager->flush();
        $ids = $this->idsOf($entries);

        self::assertEqualsCanonicalizing($ids, $this->repository()->deleteUnprotectedEntries($ids));
        self::assertSame([], $this->remainingGuids());
    }

    public function testARootGoesWithItsChainAndAContinuationNeverGoesOnItsOwn(): void
    {
        [$root, $chain] = $this->persistThread($this->feed, 2);
        $chainIds = $this->idsOf($chain);

        self::assertSame([], $this->repository()->deleteUnprotectedEntries([$chainIds[0]]));
        self::assertSame(
            [$chainIds[1], $chainIds[0], $root->requireId()],
            $this->repository()->deleteUnprotectedEntries([$root->requireId()]),
        );
        self::assertSame([], $this->remainingGuids());
    }

    public function testAContinuationNeitherCountsTowardTheKeepNorIsSelected(): void
    {
        [$root] = $this->persistThread($this->feed, 2);
        $this->entry('newer', '2026-11-30 10:00:00');
        $feedId = $this->feed->requireId();
        $cutoff = new \DateTimeImmutable('2026-12-01 00:00:00');

        self::assertSame([], $this->repository()->idsPastBoundary($feedId, 2));
        self::assertSame([$root->requireId()], $this->repository()->idsPastBoundary($feedId, 1));
        self::assertSame([$root->requireId()], $this->repository()->staleIdsPastBoundary($feedId, 1, $cutoff));
        self::assertSame([], $this->repository()->feedIdsOverCap(2));
    }

    public function testTheOverCapTallyWalksTheFeedRootIndex(): void
    {
        $this->entry('first');
        $this->entry('second');
        $this->startRecordingQueries();

        self::assertSame([$this->feed->requireId()], $this->repository()->feedIdsOverCap(1));
        self::assertSame([], $this->repository()->feedIdsOverCap(2));
        self::assertCount(2, $this->recordedQueriesMatching('#^SELECT /\*\+ INDEX\(e\d+_ idx_entry_feed_root\) \*/ #'));
    }

    public function testASavedFeedsContinuationIsNoUnsavedEntryOfItsOwn(): void
    {
        [$root] = $this->persistThread($this->feed, 2);

        self::assertSame(
            [$root->requireId()],
            $this->repository()->unsavedIdsInSavedFeed($this->feed->requireId()),
        );
    }

    public function testNoIdsDeleteNothing(): void
    {
        self::assertSame([], $this->repository()->deleteUnprotectedEntries([]));
    }

    /** @return list<list<int>> the id where the cap, age and saved-feed selections each pick it */
    private function selectionsHolding(int $entryId): array
    {
        $feedId = $this->feed->requireId();
        $cutoff = new \DateTimeImmutable(self::FETCHED_AT);

        return array_map(
            static fn (array $selected): array => array_values(array_intersect($selected, [$entryId])),
            [
                $this->repository()->idsPastBoundary($feedId, 1),
                $this->repository()->staleIdsPastBoundary($feedId, 1, $cutoff),
                $this->repository()->unsavedIdsInSavedFeed($feedId),
            ],
        );
    }

    private function repository(): RetentionRepository
    {
        return new RetentionRepository(
            $this->entityManager,
            ThreadChains::repository($this->entityManager),
        );
    }

    private function entry(string $guid, string $fetched = self::FETCHED_AT): Entry
    {
        $fetchedAt = new \DateTimeImmutable($fetched);
        $entry = new Entry($this->feed, $guid, null, $guid, $fetchedAt, $fetchedAt);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function state(Entry $entry): EntryState
    {
        $state = new EntryState($this->user, $entry);
        $this->entityManager->persist($state);

        return $state;
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private function idsOf(array $entries): array
    {
        return array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
    }

    /** @return list<string> */
    private function remainingGuids(): array
    {
        $this->entityManager->clear();
        $entries = $this->entityManager->getRepository(Entry::class)->findAll();

        return array_map(static fn (Entry $entry): string => $entry->getGuid(), $entries);
    }
}
