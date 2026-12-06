<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/**
 * ~145k entries with the dev database's per-feed spread: most feeds small, a few dozen near the 2 000 cap and a few
 * over it; the article feeds the main user subscribed late stay small, as on dev. Replies sit in a handful of the
 * main user's networked feeds, most of them in six busy timelines, each answering a different root: the spread that
 * makes `parent_id` look selective to MySQL, as it did on dev (#2753). Ids follow the fetch time, as ingest
 * assigns them.
 */
final readonly class EntriesSeeder implements AreaSeederInterface
{
    private const int BUSY_THREADED_FEEDS = 6;

    private const int QUIET_THREADED_FEEDS = 20;

    /** Entries per feed: [weight, fewest, most], after the dev database on 2026-12-06. */
    private const array SMALL_FEED_SIZES = [[31, 0, 0], [51, 1, 9], [635, 10, 40], [94, 50, 199]];

    /** Article feeds the main user subscribed late are small; the rest of dev's sizes go to the other ones. */
    private const array LATE_SUBSCRIBED_FEED_SIZES = [[431, 10, 19], [42, 20, 40]];

    private const array ARTICLE_FEED_SIZES = [
        [31, 0, 0], [51, 1, 9], [204, 10, 40], [94, 50, 199], [43, 200, 499], [29, 500, 999], [58, 1_700, 2_000],
    ];

    private const int RETENTION_CAP = 2_000;

    public function seed(SeedContext $context): void
    {
        $drafts = new EntryDrafts($context);
        $this->draftFeeds($context, $drafts);
        $sortedDrafts = $drafts->sortByAge();

        $context->inserter->insertRows('canonical_item', [
            'id', 'kind', 'canonical_key', 'key_hash', 'created_at', 'comment_count', 'score', 'like_count',
        ], $drafts->canonicalItemRows);

        $entryRows = new EntryRows($context);
        $context->inserter->insertRows('entry', EntryRows::COLUMNS, $entryRows->buildRows($sortedDrafts), 500);
        $context->publishEntries($entryRows->rootIdsByFeed, $entryRows->feedIdByEntry, $entryRows->secondsAgoByEntry);
    }

    private function draftFeeds(SeedContext $context, EntryDrafts $drafts): void
    {
        $random = $context->random;
        $mainFeedIds = array_fill_keys($context->subscribedFeedIdsByUser[$context->mainUserId()], true);
        $mainNetworkFeeds = array_values(array_filter(
            $context->feeds,
            static fn (SeededFeed $feed): bool => $feed->isOnNetwork() && isset($mainFeedIds[$feed->id]),
        ));
        $mainTimelines = array_values(array_filter(
            $mainNetworkFeeds,
            static fn (SeededFeed $feed): bool => $feed->isTimeline(),
        ));
        $busyFeedIds = array_fill_keys(array_map(
            static fn (SeededFeed $feed): int => $feed->id,
            $random->pickSome($mainTimelines, self::BUSY_THREADED_FEEDS),
        ), true);
        $quietFeedIds = array_fill_keys(array_map(
            static fn (SeededFeed $feed): int => $feed->id,
            $random->pickSome(
                array_values(array_filter(
                    $mainNetworkFeeds,
                    static fn (SeededFeed $feed): bool => !isset($busyFeedIds[$feed->id]),
                )),
                self::QUIET_THREADED_FEEDS,
            ),
        ), true);

        foreach ($context->feeds as $feed) {
            match (true) {
                isset($busyFeedIds[$feed->id]) => $drafts->addFeed(
                    $feed,
                    $random->pickInt(900, 1_500),
                    $random->pickInt(250, 550),
                ),
                isset($quietFeedIds[$feed->id]) => $drafts->addFeed(
                    $feed,
                    max(60, $this->pickFeedSize($random, self::SMALL_FEED_SIZES)),
                    $random->pickInt(5, 40),
                ),
                $feed->isOnNetwork() => $drafts->addFeed(
                    $feed,
                    $this->pickFeedSize($random, self::SMALL_FEED_SIZES),
                    0,
                ),
                isset($context->lateSubscribedFeedIds[$feed->id]) => $drafts->addFeed(
                    $feed,
                    $this->pickFeedSize($random, self::LATE_SUBSCRIBED_FEED_SIZES),
                    0,
                ),
                default => $drafts->addFeed($feed, $this->pickFeedSize($random, self::ARTICLE_FEED_SIZES), 0),
            };
        }
    }

    /** @param non-empty-list<array{int, int, int}> $sizes */
    private function pickFeedSize(SeedRandom $random, array $sizes): int
    {
        [$fewest, $most] = $random->pickRange($sizes);

        return $most === self::RETENTION_CAP && $random->isChance(0.1)
            ? $random->pickInt(self::RETENTION_CAP + 1, self::RETENTION_CAP + 150)
            : $random->pickInt($fewest, $most);
    }
}
