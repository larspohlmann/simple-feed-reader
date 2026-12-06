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

    /** @var array<int, list<int>> user id => subscription ids */
    public private(set) array $subscriptionIdsByUser = [];

    /** @var array<int, list<int>> user id => subscribed feed ids, in the order of their subscriptions */
    public private(set) array $subscribedFeedIdsByUser = [];

    /** @var array{first: int, last: int} */
    public private(set) array $entryIdRange = ['first' => 0, 'last' => 0];

    /** @var array<int, list<int>> feed id => the ids of its thread roots, oldest first */
    public private(set) array $rootEntryIdsByFeed = [];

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

    /** @param array<int, list<int>> $rootEntryIdsByFeed */
    public function publishEntries(int $lastEntryId, array $rootEntryIdsByFeed): void
    {
        $this->entryIdRange = ['first' => 1, 'last' => $lastEntryId];
        $this->rootEntryIdsByFeed = $rootEntryIdsByFeed;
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
