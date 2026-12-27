<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Repository\MutedEntryRepository;
use App\Repository\SubscriptionEntryCountRepository;
use App\Repository\UnreadCountRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\StateMarks;

final class MutedEntryCountsTest extends DbTestCase
{
    use MutesEntries;

    private const string AT = '2026-11-29 12:00:00';

    private User $user;

    private Subscription $subscription;

    private Rule $rule;

    /** @var list<Entry> ten entries: 0-1 muted and unread, 2 muted, starred and read, 3-4 unread, 5-9 read */
    private array $entries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('muted-counts@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->user);
        $feed = $this->persistFeed('https://muted-counts.example/feed.xml');
        $this->subscription = new Subscription($this->user, $feed, new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->subscription);
        $this->rule = $this->persistRule($this->user, RuleConditionKind::Words, 'election');
        for ($index = 0; $index < 10; ++$index) {
            $this->entries[] = $this->persistEntry($feed, 'Entry ' . $index);
        }
        $this->hideAsRead(...\array_slice($this->entries, 5));
        $this->hideAsRead($this->entries[2]);
        $this->markStarred($this->entries[2]);
        foreach ([0, 1, 2] as $index) {
            $this->muteEntry($this->user, $this->entries[$index], $this->rule);
        }
    }

    public function testUnreadCountsLeaveMutedEntriesOutButCountExemptOnes(): void
    {
        $subscriptionId = $this->subscription->requireId();
        $userId = $this->user->requireId();

        self::assertSame([$subscriptionId => 2], $this->unreadCounts()->perSubscription($userId));

        $this->markStarred($this->entries[0]);

        $perSubscription = $this->unreadCounts()->perSubscription($userId);
        self::assertSame([$subscriptionId => 3], $perSubscription);
        self::assertSame(3, $this->unreadCounts()->allItems($userId, $perSubscription));
    }

    public function testEntryTotalsLeaveMutedEntriesOut(): void
    {
        $tallies = $this->entryCounts()->forUser($this->user->requireId());

        self::assertSame(8, $tallies[$this->subscription->requireId()]->count);
    }

    public function testAMutedNewestEntryIsNotNamedAsTheNewest(): void
    {
        $this->muteEntry($this->user, $this->entries[9], $this->rule);

        $tallies = $this->entryCounts()->forUser($this->user->requireId());

        self::assertSame(
            $this->entries[8]->requireId(),
            $tallies[$this->subscription->requireId()]->newestEntryId,
        );
    }

    public function testEachRuleCountsOnlyWhatItHides(): void
    {
        self::assertSame(
            [$this->rule->requireId() => 2],
            $this->mutedEntries()->countHiddenByRuleForUser($this->user->requireId()),
        );
    }

    public function testARuleCountsNothingForAFeedTheUserDoesNotFollow(): void
    {
        $this->entityManager->remove($this->subscription);
        $this->entityManager->flush();

        self::assertSame([], $this->mutedEntries()->countHiddenByRuleForUser($this->user->requireId()));
    }

    private function hideAsRead(Entry ...$entries): void
    {
        foreach ($entries as $entry) {
            $state = new EntryState($this->user, $entry);
            $state->hide(new \DateTimeImmutable(self::AT));
            $this->entityManager->persist($state);
        }
        $this->entityManager->flush();
    }

    private function markStarred(Entry $entry): void
    {
        $state = $this->entityManager->getRepository(EntryState::class)->findOneBy([
            'user' => $this->user,
            'entry' => $entry,
        ]) ?? new EntryState($this->user, $entry);
        $this->entityManager->persist(StateMarks::markFavorite($state));
        $this->entityManager->flush();
    }

    private function unreadCounts(): UnreadCountRepository
    {
        $counts = self::getContainer()->get(UnreadCountRepository::class);
        self::assertInstanceOf(UnreadCountRepository::class, $counts);

        return $counts;
    }

    private function entryCounts(): SubscriptionEntryCountRepository
    {
        $counts = self::getContainer()->get(SubscriptionEntryCountRepository::class);
        self::assertInstanceOf(SubscriptionEntryCountRepository::class, $counts);

        return $counts;
    }

    private function mutedEntries(): MutedEntryRepository
    {
        $entries = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(MutedEntryRepository::class, $entries);

        return $entries;
    }
}
