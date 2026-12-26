<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use App\Enum\EntryTrait;
use App\Enum\SourceFormat;

/** Four users, 980 feeds (some on a network, a few of them profiles) and each user's subscriptions. */
final readonly class UsersAndFeedsSeeder implements AreaSeederInterface
{
    private const int FEEDS = 980;

    private const int PROFILE_FEEDS = 29;

    private const int TIMELINE_FEEDS = 118;

    private const int SUBSTACK_FEEDS = 38;

    private const int WORDPRESS_FEEDS = 5;

    private const int MIXCLOUD_FEEDS = 3;

    /** user id => subscriptions; the first is the main user */
    private const array SUBSCRIPTIONS_PER_USER = [1 => 902, 2 => 200, 3 => 20, 4 => 10];

    private const array API_FORMAT_BY_NETWORK = [
        'bluesky' => SourceFormat::BLUESKY_API,
        'mastodon' => SourceFormat::MASTODON_API,
        'lemmy' => SourceFormat::LEMMY_API,
    ];

    private const int DAY = 86_400;

    /** The main user's newest shared stamp; on dev only small article feeds, subscribed late, carry it. */
    private const int LATE_SUBSCRIPTION_STAMP = 5 * self::DAY + 14_400;

    /** On dev the late subscriptions came in one import, marked read 22 minutes later. */
    private const int LATE_IMPORT_LEAD = 1_320;

    /** user id => days before the seed date the rest were subscribed: [weight, fewest, most], after dev (2026-12-06) */
    private const array SUBSCRIBED_DAYS_AGO = [
        1 => [[152, 11, 14], [95, 15, 65], [183, 72, 134]],
        2 => [[1, 72, 380]],
        3 => [[1, 50, 65]],
        4 => [[1, 72, 380]],
    ];

    /**
     * user id => [weight, seconds before the seed date or null for never]. Mark-all-read stamps every subscription at
     * once, so on dev nearly all of them carry one of a few shared stamps, days to weeks old (2026-12-06).
     */
    private const array MARKED_READ_STAMPS = [
        1 => [[473, self::LATE_SUBSCRIPTION_STAMP], [409, 10 * self::DAY + 14_000], [9, 10 * self::DAY + 14_700],
            [5, 10 * self::DAY + 14_690], [3, 10 * self::DAY + 14_680], [3, null]],
        2 => [[194, 82 * self::DAY], [2, null]],
        3 => [[19, 9 * self::DAY]],
        4 => [[1, null]],
    ];

    public function seed(SeedContext $context): void
    {
        $this->seedUsers($context);
        $feeds = $this->buildFeeds($context->random);
        $context->inserter->insertRows('feed', [
            'id', 'url', 'site_url', 'title', 'description', 'favicon_url', 'status', 'last_fetched_at',
            'next_fetch_at', 'fetch_interval_minutes', 'consecutive_failures', 'last_error_message', 'source_format',
            'last_successful_fetch_at', 'last_new_entry_at', 'network', 'platform', 'language',
        ], $this->buildFeedRows($context, $feeds));
        $context->publishFeeds($feeds);
        $this->seedSubscriptions($context);
    }

    private function seedUsers(SeedContext $context): void
    {
        $rows = [];
        foreach (array_keys(self::SUBSCRIPTIONS_PER_USER) as $userId) {
            $joined = $context->formatSecondsAgo(400 * self::DAY - $userId * self::DAY);
            $rows[] = [
                $userId,
                \sprintf('perf-user-%d@example.test', $userId),
                $userId === $context->mainUserId() ? '["ROLE_ADMIN"]' : '[]',
                'active',
                $joined,
                $joined,
                $joined,
                $context->formatSecondsAgo($userId * 3_600),
                'en',
            ];
        }
        $context->inserter->insertRows('app_user', [
            'id', 'email', 'roles', 'status', 'created_at', 'approved_at', 'email_verified_at', 'last_login_at',
            'locale',
        ], $rows);
        $this->seedSettingsRows($context);
        $context->publishUsers(array_values(array_filter(
            array_keys(self::SUBSCRIPTIONS_PER_USER),
            static fn (int $userId): bool => $userId !== $context->mainUserId(),
        )));
    }

    /**
     * The rows UserSettingsRowsListener creates with every account; the columns not named keep their defaults.
     * The main user hides YouTube Shorts, so every list and count is explained with that condition at work.
     */
    private function seedSettingsRows(SeedContext $context): void
    {
        $userRows = [];
        $readingRows = [];
        $sharingRows = [];
        $directoryScopeRows = [];
        foreach (array_keys(self::SUBSCRIPTIONS_PER_USER) as $userId) {
            $userRows[] = [$userId];
            $readingRows[] = [$userId, $userId === $context->mainUserId() ? EntryTrait::YouTubeShort->bit() : 0];
            $sharingRows[] = [$userId, '[]'];
            $directoryScopeRows[] = [$userId, '[]', '[]'];
        }
        $context->inserter->insertRows('user_reading_settings', ['user_id', 'hidden_traits'], $readingRows);
        $context->inserter->insertRows('user_digest_settings', ['user_id'], $userRows);
        $context->inserter->insertRows('user_sharing_settings', ['user_id', 'hidden_targets'], $sharingRows);
        $context->inserter->insertRows(
            'user_feed_directory_scope',
            ['user_id', 'countries', 'languages'],
            $directoryScopeRows,
        );
    }

    /** @return list<SeededFeed> */
    private function buildFeeds(SeedRandom $random): array
    {
        $formats = [
            ...array_fill(0, self::PROFILE_FEEDS, 'profile'),
            ...array_fill(0, self::TIMELINE_FEEDS, 'timeline'),
            ...array_fill(0, self::SUBSTACK_FEEDS, 'substack'),
            ...array_fill(0, self::WORDPRESS_FEEDS, SourceFormat::WP_JSON),
            ...array_fill(0, self::MIXCLOUD_FEEDS, SourceFormat::MIXCLOUD_API),
        ];
        $formats = $random->shuffle([
            ...$formats,
            ...array_fill(0, self::FEEDS - \count($formats), SourceFormat::XML),
        ]);

        $feeds = [];
        foreach ($formats as $index => $format) {
            $feeds[] = $this->buildFeed($random, $index + 1, $format);
        }

        return $feeds;
    }

    private function buildFeed(SeedRandom $random, int $id, string $format): SeededFeed
    {
        if ($format === 'substack') {
            return new SeededFeed($id, null, SourceFormat::XML, 'substack');
        }
        if ($format !== 'profile' && $format !== 'timeline') {
            return new SeededFeed($id, null, $format);
        }

        $network = $this->pickNetwork($random);

        return new SeededFeed(
            $id,
            $network,
            $format === 'profile' ? SourceFormat::XML : self::API_FORMAT_BY_NETWORK[$network],
        );
    }

    private function pickNetwork(SeedRandom $random): string
    {
        $draw = $random->pickInt(1, 100);

        return match (true) {
            $draw <= 55 => 'bluesky',
            $draw <= 85 => 'mastodon',
            default => 'lemmy',
        };
    }

    /**
     * @param list<SeededFeed> $feeds
     * @return iterable<list<mixed>>
     */
    private function buildFeedRows(SeedContext $context, array $feeds): iterable
    {
        $random = $context->random;
        foreach ($feeds as $feed) {
            $status = $this->pickStatus($random);
            $failures = $status === 'active' ? 0 : $random->pickInt(1, 12);
            $fetchedSecondsAgo = $random->pickInt(60, 3_600);
            $interval = $random->pickFrom([30, 60, 60, 120, 240]);
            yield [
                $feed->id,
                $this->buildFeedUrl($feed),
                \sprintf('https://%s/', $feed->host()),
                \sprintf('Perf feed %d', $feed->id),
                $random->isChance(0.6) ? \sprintf('What feed %d writes about.', $feed->id) : null,
                $random->isChance(0.7) ? \sprintf('https://%s/favicon.ico', $feed->host()) : null,
                $status,
                $context->formatSecondsAgo($fetchedSecondsAgo),
                $context->formatSecondsAgo($fetchedSecondsAgo - $interval * 60),
                $interval,
                $failures,
                $failures === 0 ? null : 'HTTP 503 Service Unavailable',
                $feed->sourceFormat,
                $context->formatSecondsAgo($fetchedSecondsAgo + $failures * $interval * 60),
                $context->formatSecondsAgo($fetchedSecondsAgo + $random->pickInt(0, 3 * self::DAY)),
                $feed->network,
                $feed->platform,
                $feed->isTimeline() || !$random->isChance(0.5) ? null : $random->pickFrom(['en', 'en', 'de', 'fr']),
            ];
        }
    }

    private function pickStatus(SeedRandom $random): string
    {
        return match (true) {
            $random->isChance(0.002) => 'gone',
            $random->isChance(0.035) => 'erroring',
            default => 'active',
        };
    }

    private function buildFeedUrl(SeededFeed $feed): string
    {
        return match (true) {
            $feed->isTimeline() => \sprintf('%s://account/%d/home', $feed->sourceFormat, $feed->id),
            $feed->network === 'bluesky' => \sprintf('https://bsky.app/profile/user%d.bsky.social/rss', $feed->id),
            $feed->network === 'mastodon' => \sprintf('https://mastodon.example/@user%d.rss', $feed->id),
            $feed->network === 'lemmy' => \sprintf('https://lemmy.example/feeds/c/community%d.xml', $feed->id),
            $feed->platform === 'substack' => \sprintf('https://writer%d.substack.com/feed', $feed->id),
            $feed->sourceFormat === SourceFormat::WP_JSON => \sprintf('https://%s/wp-json/wp/v2/posts', $feed->host()),
            $feed->sourceFormat === SourceFormat::MIXCLOUD_API => \sprintf(
                'https://api.mixcloud.com/user%d/cloudcasts/',
                $feed->id,
            ),
            default => \sprintf('https://%s/feed.xml', $feed->host()),
        };
    }

    /** A storable stamp drawn after the user's dev distribution, or null for a subscription never marked read. */
    public function pickMarkedReadUntil(SeedContext $context, int $userId): ?string
    {
        $stamps = self::MARKED_READ_STAMPS[$userId];
        $draw = $context->random->pickInt(1, array_sum(array_column($stamps, 0)));
        [, $secondsAgo] = array_pop($stamps);
        foreach ($stamps as [$weight, $stampSecondsAgo]) {
            if ($draw <= $weight) {
                $secondsAgo = $stampSecondsAgo;
                break;
            }
            $draw -= $weight;
        }

        return $secondsAgo === null ? null : $context->formatSecondsAgo($secondsAgo);
    }

    private function seedSubscriptions(SeedContext $context): void
    {
        $random = $context->random;
        $feedIds = array_map(static fn (SeededFeed $feed): int => $feed->id, $context->feeds);
        $rows = [];
        $subscriptionId = 0;
        $lateStamp = $context->formatSecondsAgo(self::LATE_SUBSCRIPTION_STAMP);
        $lateFeedIds = [];
        $subscribedSecondsAgo = [];
        foreach (self::SUBSCRIPTIONS_PER_USER as $userId => $count) {
            $subscribedFeedIds = $random->shuffle($random->pickSome($feedIds, $count));
            $subscriptionIds = [];
            foreach ($subscribedFeedIds as $position => $feedId) {
                $subscriptionIds[] = ++$subscriptionId;
                $markedReadUntil = $this->pickMarkedReadUntil($context, $userId);
                $isLate = $userId === $context->mainUserId() && $markedReadUntil === $lateStamp;
                if ($isLate) {
                    $lateFeedIds[] = $feedId;
                }
                $subscribedSecondsAgo[$subscriptionId] = $isLate
                    ? self::LATE_SUBSCRIPTION_STAMP + self::LATE_IMPORT_LEAD
                    : $random->pickInRanges(self::SUBSCRIBED_DAYS_AGO[$userId]) * self::DAY
                        - $random->pickInt(0, self::DAY - 1);
                $rows[] = [
                    $subscriptionId,
                    $random->isChance(0.08) ? \sprintf('My feed %d', $feedId) : null,
                    $markedReadUntil,
                    $context->formatSecondsAgo($subscribedSecondsAgo[$subscriptionId]),
                    $userId,
                    $feedId,
                    $position,
                    $random->isChance(0.02) ? 0 : 1,
                ];
            }
            $context->publishSubscriptions($userId, $subscriptionIds, $subscribedFeedIds);
        }
        $context->publishLateSubscribedFeeds($lateFeedIds);
        $context->publishSubscribedSecondsAgo($subscribedSecondsAgo);

        $context->inserter->insertRows('subscription', [
            'id', 'custom_title', 'marked_read_until', 'created_at', 'user_id', 'feed_id', 'position',
            'include_in_all_items',
        ], $rows);
    }
}
