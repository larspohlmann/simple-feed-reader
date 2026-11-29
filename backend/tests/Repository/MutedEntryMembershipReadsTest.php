<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\MutedTerm;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Enum\MutedTermKind;
use App\Repository\EntryListPage;
use App\Repository\EntryListRepository;
use App\Repository\EntrySearchQuery;
use App\Repository\SavedSearchEntryRepository;
use App\Repository\YourStreamEntryRepository;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Service\Outbound\Mail\Digest\DigestEntryFinder;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\StateMarks;

final class MutedEntryMembershipReadsTest extends DbTestCase
{
    use MutesEntries;

    private const string AT = '2026-11-29 12:00:00';

    private User $user;

    private Feed $feed;

    private MutedTerm $term;

    private Entry $muted;

    private Entry $starred;

    private Entry $plain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('muted-members@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->user);
        $this->feed = $this->persistFeed('https://muted-members.example/feed.xml');
        $this->entityManager->persist(new Subscription($this->user, $this->feed, new \DateTimeImmutable(self::AT)));
        $this->term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'election');
        $this->muted = $this->mutedEntry('Election A');
        $this->starred = $this->mutedEntry('Election B');
        $this->plain = $this->persistEntry($this->feed, 'Election C');
        $state = StateMarks::markFavorite(new EntryState($this->user, $this->starred));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    public function testYourStreamHidesMutedMembersFromTheListTheUnreadIdsAndTheTally(): void
    {
        $userId = $this->user->requireId();
        foreach ([$this->muted, $this->starred, $this->plain] as $entry) {
            $this->entityManager->persist(
                new YourStreamEntry($this->user, $entry, new \DateTimeImmutable(self::AT), 1.0, 'stem'),
            );
        }
        $this->entityManager->flush();
        $expected = $this->sorted([$this->starred, $this->plain]);

        $listed = array_map(
            static fn ($row): int => $row->entry->requireId(),
            $this->streamEntries()->listMembers($userId, new EntryListPage()),
        );
        sort($listed);
        $unread = $this->streamEntries()->findUnreadMemberIdsUpTo(
            $userId,
            new \DateTimeImmutable('2026-12-31 00:00:00'),
        );
        sort($unread);
        $tally = $this->streamEntries()->countMembersAndUnread($userId);

        self::assertSame($expected, $listed);
        self::assertSame($expected, $unread);
        self::assertSame(2, $tally->entryCount);
    }

    public function testTheDigestLeavesMutedMembersOut(): void
    {
        $search = new SavedSearch($this->user, 'election', false);
        $this->entityManager->persist($search);
        foreach ([$this->muted, $this->starred, $this->plain] as $entry) {
            $this->entityManager->persist(new SavedSearchEntry($search, $entry, new \DateTimeImmutable(self::AT)));
        }
        $this->entityManager->flush();
        $finder = new DigestEntryFinder($this->members(), $this->entries());

        $matches = $finder->matchesSince(
            $search,
            $this->user->requireId(),
            new \DateTimeImmutable('2026-11-01 00:00:00'),
        );

        self::assertSame(2, $matches->totalCount);
        $ids = array_map(static fn ($row): int => $row->entry->requireId(), $matches->entries);
        sort($ids);
        self::assertSame($this->sorted([$this->starred, $this->plain]), $ids);
    }

    public function testMarkReadLeavesAMutedMatchUnreadAndMarksAnExemptOne(): void
    {
        $until = new \DateTimeImmutable('2026-12-31 00:00:00');

        $ids = $this->entries()->unreadMatchingEntryIdsForUser(
            new EntrySearchQuery($this->user->requireId(), SearchTermsModel::fromInput('election')),
            $until,
        );
        sort($ids);

        self::assertSame($this->sorted([$this->starred, $this->plain]), $ids);
    }

    private function mutedEntry(string $title): Entry
    {
        $entry = $this->persistEntry($this->feed, $title);
        $this->muteEntry($this->user, $entry, $this->term);

        return $entry;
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

    private function streamEntries(): YourStreamEntryRepository
    {
        $repository = self::getContainer()->get(YourStreamEntryRepository::class);
        self::assertInstanceOf(YourStreamEntryRepository::class, $repository);

        return $repository;
    }

    private function entries(): EntryListRepository
    {
        $repository = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $repository);

        return $repository;
    }

    private function members(): SavedSearchEntryRepository
    {
        $repository = self::getContainer()->get(SavedSearchEntryRepository::class);
        self::assertInstanceOf(SavedSearchEntryRepository::class, $repository);

        return $repository;
    }
}
