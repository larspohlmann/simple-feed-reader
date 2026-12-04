<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Repository\EntryShareRepository;
use App\Repository\EntryStateRepository;
use App\Repository\MutedEntryRepository;
use App\Repository\SubscribedEntryCountRepository;
use App\Repository\SubscriptionActivityRepository;
use App\Repository\SubscriptionEntryCountRepository;
use App\Repository\UnreadCountRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryShareFixtures;
use App\Tests\Support\StateMarks;
use App\Tests\Support\StoresThreads;

final class ContinuationCountsTest extends DbTestCase
{
    use StoresThreads;

    private const string AT = '2026-11-29 12:00:00';

    private User $user;

    private Feed $feed;

    private Subscription $subscription;

    /** @var list<Entry> the root, then its two continuations */
    private array $thread;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('continuation-counts@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->user);
        $this->feed = $this->persistFeed('https://continuation-counts.example/feed.xml');
        $this->subscription = new Subscription($this->user, $this->feed, new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->subscription);
        [$root, $continuations] = $this->persistThread($this->feed, 2);
        $this->thread = [$root, ...$continuations];
    }

    public function testTheUnreadCountCountsTheRootOnly(): void
    {
        $unreadCounts = self::getContainer()->get(UnreadCountRepository::class);
        self::assertInstanceOf(UnreadCountRepository::class, $unreadCounts);

        self::assertSame(
            [$this->subscription->requireId() => 1],
            $unreadCounts->perSubscription($this->user->requireId()),
        );
    }

    public function testTheEntryTotalCountsTheRootOnly(): void
    {
        $entryCounts = self::getContainer()->get(SubscriptionEntryCountRepository::class);
        self::assertInstanceOf(SubscriptionEntryCountRepository::class, $entryCounts);

        self::assertSame([$this->subscription->requireId() => 1], $entryCounts->forUser($this->user->requireId()));
    }

    public function testTheStateCountsCountTheRootOnly(): void
    {
        foreach ($this->thread as $entry) {
            $state = StateMarks::markKept(StateMarks::markFavorite(new EntryState($this->user, $entry)));
            $state->markViewed(new \DateTimeImmutable(self::AT));
            $this->entityManager->persist($state);
        }
        $this->entityManager->flush();
        $states = $this->entityManager->getRepository(EntryState::class);
        self::assertInstanceOf(EntryStateRepository::class, $states);
        $userId = $this->user->requireId();

        self::assertSame(['favorites' => 1, 'kept' => 1, 'viewed' => 1], $states->stateCountsForUser($userId));
        self::assertSame(
            [['feedId' => $this->feed->requireId(), 'readCount' => 1]],
            $states->readCountsByFeed($userId, 10),
        );
    }

    public function testTheShareCountCountsTheRootOnly(): void
    {
        foreach ($this->thread as $entry) {
            EntryShareFixtures::share($this->entityManager, $this->user, $entry, new \DateTimeImmutable(self::AT));
        }
        $this->entityManager->flush();
        $shares = $this->entityManager->getRepository(EntryShare::class);
        self::assertInstanceOf(EntryShareRepository::class, $shares);

        self::assertSame(1, $shares->countForUser($this->user->requireId()));
    }

    public function testTheHiddenByTermCountCountsTheRootOnly(): void
    {
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'thread');
        foreach ($this->thread as $entry) {
            $this->muteEntry($this->user, $entry, $term);
        }
        $mutedEntries = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);

        self::assertSame(
            [$term->requireId() => 1],
            $mutedEntries->countHiddenByTermForUser($this->user->requireId()),
        );
    }

    public function testTheArrivalsPerDayCountTheRootOnly(): void
    {
        $activity = self::getContainer()->get(SubscriptionActivityRepository::class);
        self::assertInstanceOf(SubscriptionActivityRepository::class, $activity);

        $rows = $activity->arrivalCountsSince(
            [$this->feed->requireId()],
            new \DateTimeImmutable('2026-11-29 00:00:00'),
        );

        self::assertSame([['feedId' => $this->feed->requireId(), 'day' => '2026-11-29', 'count' => 1]], $rows);
    }

    public function testTheReadsPerDayCountTheRootOnly(): void
    {
        foreach ($this->thread as $entry) {
            $state = new EntryState($this->user, $entry);
            $state->markViewed(new \DateTimeImmutable(self::AT));
            $this->entityManager->persist($state);
        }
        $this->entityManager->flush();
        $activity = self::getContainer()->get(SubscriptionActivityRepository::class);
        self::assertInstanceOf(SubscriptionActivityRepository::class, $activity);

        $rows = $activity->readCountsSince(
            [$this->subscription->requireId()],
            new \DateTimeImmutable('2026-11-29 00:00:00'),
        );

        self::assertSame(
            [['subscriptionId' => $this->subscription->requireId(), 'day' => '2026-11-29', 'count' => 1]],
            $rows,
        );
    }

    public function testTheBackupsEntryCeilingCountsTheRootOnly(): void
    {
        $this->entityManager->flush();
        $ceiling = self::getContainer()->get(SubscribedEntryCountRepository::class);
        self::assertInstanceOf(SubscribedEntryCountRepository::class, $ceiling);

        self::assertSame(1, $ceiling->countSubscribedEntries($this->user->requireId()));
    }
}
