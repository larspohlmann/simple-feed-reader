<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/** One seeding pass: its tools, its date, and the ids each area seeder publishes for the ones after it. */
final class SeedContext
{
    /** @var list<int> */
    public private(set) array $otherUserIds = [];

    /** @var list<SeededFeed> */
    public private(set) array $feeds = [];

    /** @var array<int, SeededFeed> */
    public private(set) array $feedsById = [];

    /** @var array<int, list<int>> user id => subscription ids */
    public private(set) array $subscriptionIdsByUser = [];

    /** @var array<int, list<int>> user id => subscribed feed ids, in the order of their subscriptions */
    public private(set) array $subscribedFeedIdsByUser = [];

    /** @var array<int, int> subscription id => seconds before the seed date it was made */
    public private(set) array $subscribedSecondsAgoBySubscription = [];

    /** @var array<int, true> feed id => set, the main user's late subscriptions, marked read days ago */
    public private(set) array $lateSubscribedFeedIds = [];

    /** @var array{first: int, last: int} */
    public private(set) array $entryIdRange = ['first' => 0, 'last' => 0];

    /** @var array<int, list<int>> feed id => the ids of its thread roots, oldest first */
    public private(set) array $rootEntryIdsByFeed = [];

    /** @var array<int, int> entry id => feed id */
    public private(set) array $feedIdByEntry = [];

    /** @var array<int, int> entry id => seconds before the seed date it was fetched */
    public private(set) array $secondsAgoByEntry = [];

    /** @var array<int, list<int>> user id => the entries they favourited or kept */
    public private(set) array $savedEntryIdsByUser = [];

    /** @var array<int, int> entry id => the shared link of its first link card */
    public private(set) array $sharedLinkIdByEntry = [];

    /** @var array<int, string> shared link id => the site it lands on */
    public private(set) array $siteBySharedLink = [];

    public function __construct(
        public readonly BulkInserter $inserter,
        public readonly SeedRandom $random,
        public readonly \DateTimeImmutable $seededOn,
    ) {
    }

    public function mainUserId(): int
    {
        return PerfDataset::MAIN_USER_ID;
    }

    /** @param list<int> $otherUserIds */
    public function publishUsers(array $otherUserIds): void
    {
        $this->otherUserIds = $otherUserIds;
    }

    /** @param list<SeededFeed> $feeds */
    public function publishFeeds(array $feeds): void
    {
        $this->feeds = $feeds;
        foreach ($feeds as $feed) {
            $this->feedsById[$feed->id] = $feed;
        }
    }

    /**
     * @param list<int> $subscriptionIds
     * @param list<int> $feedIds the feed of each subscription, in the same order
     */
    public function publishSubscriptions(int $userId, array $subscriptionIds, array $feedIds): void
    {
        $this->subscriptionIdsByUser[$userId] = $subscriptionIds;
        $this->subscribedFeedIdsByUser[$userId] = $feedIds;
    }

    /** @param list<int> $feedIds */
    public function publishLateSubscribedFeeds(array $feedIds): void
    {
        $this->lateSubscribedFeedIds = array_fill_keys($feedIds, true);
    }

    /** @param array<int, int> $secondsAgoBySubscription */
    public function publishSubscribedSecondsAgo(array $secondsAgoBySubscription): void
    {
        $this->subscribedSecondsAgoBySubscription = $secondsAgoBySubscription;
    }

    /**
     * @param array<int, list<int>> $rootEntryIdsByFeed
     * @param array<int, int> $feedIdByEntry ids from 1 up, in order
     * @param array<int, int> $secondsAgoByEntry
     */
    public function publishEntries(array $rootEntryIdsByFeed, array $feedIdByEntry, array $secondsAgoByEntry): void
    {
        $this->entryIdRange = ['first' => 1, 'last' => \count($feedIdByEntry)];
        $this->rootEntryIdsByFeed = $rootEntryIdsByFeed;
        $this->feedIdByEntry = $feedIdByEntry;
        $this->secondsAgoByEntry = $secondsAgoByEntry;
    }

    /** @param list<int> $entryIds */
    public function publishSavedEntries(int $userId, array $entryIds): void
    {
        $this->savedEntryIdsByUser[$userId] = $entryIds;
    }

    /**
     * @param array<int, int> $sharedLinkIdByEntry
     * @param array<int, string> $siteBySharedLink
     */
    public function publishLinkCards(array $sharedLinkIdByEntry, array $siteBySharedLink): void
    {
        $this->sharedLinkIdByEntry = $sharedLinkIdByEntry;
        $this->siteBySharedLink = $siteBySharedLink;
    }

    public function requireEntryFeed(int $entryId): SeededFeed
    {
        return $this->feedsById[$this->feedIdByEntry[$entryId] ?? 0]
            ?? throw new \LogicException(\sprintf('Entry %d was never seeded.', $entryId));
    }

    /**
     * @param list<int> $entryIds
     * @return list<int> those fetched within the given ages, in seconds before the seed date
     */
    public function collectEntryIdsAged(array $entryIds, int $newestSecondsAgo, int $oldestSecondsAgo): array
    {
        return array_values(array_filter(
            $entryIds,
            fn (int $entryId): bool => $this->secondsAgoByEntry[$entryId] >= $newestSecondsAgo
                && $this->secondsAgoByEntry[$entryId] <= $oldestSecondsAgo,
        ));
    }

    /** @return list<int> */
    public function collectSubscribedRootEntryIds(int $userId): array
    {
        $entryIds = [];
        foreach ($this->subscribedFeedIdsByUser[$userId] ?? [] as $feedId) {
            array_push($entryIds, ...$this->rootEntryIdsByFeed[$feedId] ?? []);
        }
        sort($entryIds);

        return $entryIds;
    }

    /** A storable UTC datetime this many seconds before the seed date. */
    public function formatSecondsAgo(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', $this->seededOn->getTimestamp() - $seconds);
    }
}
