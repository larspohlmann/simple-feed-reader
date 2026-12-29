<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Feed;

use App\Entity\Feed;
use App\Enum\FeedStatus;
use App\Enum\SourceFormat;
use App\Service\Ingestion\Feed\FeedScheduler;
use App\Service\Ingestion\Feed\Model\PublisherWaitModel;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Outbound\Fetch\Support\RetryAfterHeader;
use App\Service\Social\Social\PrivateFeedKindByAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class FeedSchedulerTest extends TestCase
{
    private const string EARLIER = '2026-07-21 06:00:00';

    private MockClock $clock;
    private HostThrottle $hostThrottle;
    private FeedScheduler $scheduler;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-07-21 12:00:00', 'UTC');
        $this->hostThrottle = new HostThrottle(new ArrayAdapter(clock: $this->clock), $this->clock);
        $this->scheduler = new FeedScheduler(
            $this->clock,
            $this->hostThrottle,
            new PrivateFeedKindByAddress(),
        );
    }

    public function testSuccessWithNewEntriesResetsIntervalToFloor(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 120);

        $this->scheduler->recordSuccess($feed, 3, PublisherWaitModel::none());

        // A source that shows life is polled at the floor at once, so the rest
        // of a burst interleaves instead of blocking the top of All items.
        self::assertSame(5, $feed->getFetchIntervalMinutes());
        self::assertSame(0, $feed->getConsecutiveFailures());
        self::assertSame(FeedStatus::Active, $feed->getStatus());
        self::assertSame('2026-07-21 12:00:00', $feed->getLastFetchedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-07-21 12:00:00', $feed->getLastSuccessfulFetchAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-07-21 12:05:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));

        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 8);
        $this->scheduler->recordSuccess($feed, 1, PublisherWaitModel::none());
        self::assertSame(5, $feed->getFetchIntervalMinutes());
    }

    public function testNewEntriesStampTheLastNewEntryTime(): void
    {
        $feed = new Feed('https://example.com/feed');

        $this->scheduler->recordSuccess($feed, 2, PublisherWaitModel::none());

        self::assertSame('2026-07-21 12:00:00', $feed->getLastNewEntryAt()?->format('Y-m-d H:i:s'));
    }

    public function testAnOddIntervalGrowsRoundedUp(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 7);

        $this->scheduler->recordNotModified($feed, PublisherWaitModel::none());

        self::assertSame(11, $feed->getFetchIntervalMinutes());
    }

    public function testASuccessWithNoNewEntriesLeavesTheLastNewEntryTimeUntouched(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordNewEntries(new \DateTimeImmutable('2026-07-20 08:00:00'));

        // A 200 that carried nothing new is a successful fetch, but not an
        // update: the "last new content" mark must not advance on it.
        $this->scheduler->recordSuccess($feed, 0, PublisherWaitModel::none());

        self::assertSame('2026-07-20 08:00:00', $feed->getLastNewEntryAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-07-21 12:00:00', $feed->getLastSuccessfulFetchAt()?->format('Y-m-d H:i:s'));
    }

    public function testANotModifiedFetchGrowsTheIntervalAndAddsNoNewEntryTime(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 60);
        $feed->recordNewEntries(new \DateTimeImmutable('2026-07-20 08:00:00'));

        $this->scheduler->recordNotModified($feed, PublisherWaitModel::none());

        self::assertSame(90, $feed->getFetchIntervalMinutes());
        self::assertSame('2026-07-21 12:00:00', $feed->getLastSuccessfulFetchAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-07-20 08:00:00', $feed->getLastNewEntryAt()?->format('Y-m-d H:i:s'));
    }

    public function testAThrottleCostsTheFeedNothingButItsPlaceInTheQueue(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable('2026-07-21 11:00:00'), 60);

        $this->scheduler->recordThrottled($feed, 90);

        self::assertSame('2026-07-21 12:01:30', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
        // The feed is healthy; we asked too often. Counting this as a failure
        // would set the erroring status and an hours-long backoff.
        self::assertSame(0, $feed->getConsecutiveFailures());
        self::assertSame(FeedStatus::Active, $feed->getStatus());
        self::assertSame(60, $feed->getFetchIntervalMinutes());
        self::assertNull($feed->getLastErrorMessage());
        // Untouched, so the manual refresh's cooldown still measures the last
        // time content actually arrived.
        self::assertSame('2026-07-21 11:00:00', $feed->getLastFetchedAt()?->format('Y-m-d H:i:s'));
    }

    /**
     * @return iterable<string, array{int|null, int, string}>
     */
    public static function throttleWaits(): iterable
    {
        yield 'the delay the site asked for' => [90, 60, '2026-07-21 12:01:30'];
        // Below a minute the retry would only draw a second 429, and a
        // multi-day wait is a feed nobody would see refresh again.
        yield 'a delay too short to help' => [2, 60, '2026-07-21 12:01:00'];
        yield 'a delay longer than a day' => [7 * 24 * 3600, 60, '2026-07-22 12:00:00'];
        yield 'no delay named' => [null, 60, '2026-07-21 13:00:00'];
        // A slow feed that hits one 429 must not be polled every quarter hour until it answers.
        yield 'no delay named, on a daily feed' => [null, 1440, '2026-07-21 14:00:00'];
    }

    #[DataProvider('throttleWaits')]
    public function testAThrottleWaitIsBoundedAtBothEnds(
        ?int $retryAfterSeconds,
        int $intervalMinutes,
        string $expectedNextFetch,
    ): void {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), $intervalMinutes);

        $this->scheduler->recordThrottled($feed, $retryAfterSeconds);

        self::assertSame($expectedNextFetch, $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    public function testAnAbsurdRetryAfterHeaderStillWaitsTheFullDay(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 60);

        $this->scheduler->recordThrottled($feed, RetryAfterHeader::seconds('9999999999'));

        self::assertSame('2026-07-22 12:00:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    public function testThrottlingRecordsAHostThrottleForTheWholeHost(): void
    {
        $feed = new Feed('https://www.reddit.com/r/PHP/.rss');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 60);

        $this->scheduler->recordThrottled($feed, 90);

        self::assertSame(90, $this->hostThrottle->remainingSeconds('https://www.reddit.com/r/x/comments/1/.rss'));
    }

    #[DataProvider('hostWaits')]
    public function testAFeedWaitsForItsHostWithoutLengtheningTheWait(
        int $recordedSeconds,
        int $intervalMinutes,
        int $remainingSeconds,
        string $expectedNextFetch,
    ): void {
        $this->hostThrottle->record('https://www.reddit.com/r/PHP/.rss', $recordedSeconds);
        $this->clock->sleep(60);
        $feed = new Feed('https://www.reddit.com/r/Bitwig/.rss');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), $intervalMinutes);

        $this->scheduler->waitForHost($feed);

        self::assertSame($expectedNextFetch, $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
        self::assertSame($remainingSeconds, $this->hostThrottle->remainingSeconds($feed->getUrl()));
        self::assertSame($intervalMinutes, $feed->getFetchIntervalMinutes());
        self::assertSame(0, $feed->getConsecutiveFailures());
        self::assertSame(FeedStatus::Active, $feed->getStatus());
        self::assertSame(self::EARLIER, $feed->getLastFetchedAt()?->format('Y-m-d H:i:s'));
    }

    public function testTheHostThatAnsweredIsTheOneThatWaits(): void
    {
        $feed = new Feed('https://moved.example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 60);

        $this->scheduler->recordThrottled($feed, 7200, 'https://answering.example.org/feed');

        self::assertSame(7200, $this->hostThrottle->remainingSeconds('https://answering.example.org/other'));
        self::assertSame(0, $this->hostThrottle->remainingSeconds($feed->getUrl()));
        self::assertSame('2026-07-21 14:00:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    /** @return iterable<string, array{int, int, int, string}> */
    public static function hostWaits(): iterable
    {
        yield 'the interval is longer' => [90, 60, 30, '2026-07-21 13:01:00'];
        yield 'the host waits longer' => [660, 5, 600, '2026-07-21 12:11:00'];
        yield 'a dormant feed' => [90, 720, 30, '2026-07-21 14:01:00'];
    }

    public function testAThrottleWithNoNamedDelayRationsTheHostForTheFloorOnly(): void
    {
        $feed = new Feed('https://www.reddit.com/r/PHP/.rss');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 120);

        $this->scheduler->recordThrottled($feed, null);

        self::assertSame(
            HostThrottle::MINIMUM_WAIT_SECONDS,
            $this->hostThrottle->remainingSeconds('https://www.reddit.com/r/x/comments/1/.rss'),
        );
        self::assertSame('2026-07-21 14:00:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    public function testAThrottleWithNoNamedDelayDoesNotSilenceADormantFeed(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 720);

        $this->scheduler->recordThrottled($feed, null);

        self::assertSame('2026-07-21 14:00:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
        self::assertSame(720, $feed->getFetchIntervalMinutes());
    }

    public function testQuietSuccessGrowsIntervalUpToCeiling(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 60);

        $this->scheduler->recordSuccess($feed, 0, PublisherWaitModel::none());
        self::assertSame(90, $feed->getFetchIntervalMinutes());

        // The grow-on-empty branch is capped at 2 h, so the first fetch after a
        // quiet spell cannot accumulate more than that (#643).
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 300);
        $this->scheduler->recordSuccess($feed, 0, PublisherWaitModel::none());
        self::assertSame(120, $feed->getFetchIntervalMinutes());
    }

    public function testCorruptedIntervalCannotScheduleInThePast(): void
    {
        foreach ([0, -120] as $corrupted) {
            $feed = new Feed('https://example.com/feed');
            $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), $corrupted);

            $this->scheduler->recordSuccess($feed, 0, PublisherWaitModel::none());

            self::assertSame(5, $feed->getFetchIntervalMinutes());
            self::assertGreaterThan($this->clock->now(), $feed->getNextFetchAt());
        }
    }

    public function testSuccessClearsPreviousFailureState(): void
    {
        $feed = new Feed('https://example.com/feed');
        $this->failedTimes($feed, 5);

        $this->scheduler->recordSuccess($feed, 0, PublisherWaitModel::none());

        self::assertSame(0, $feed->getConsecutiveFailures());
        self::assertNull($feed->getLastErrorMessage());
        self::assertSame(FeedStatus::Active, $feed->getStatus());
    }

    public function testFailureBacksOffExponentially(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 60);

        $this->scheduler->recordFailure($feed, 'timeout');

        self::assertSame(1, $feed->getConsecutiveFailures());
        self::assertSame(FeedStatus::Erroring, $feed->getStatus());
        self::assertSame('timeout', $feed->getLastErrorMessage());
        // 60 * 2^1 = 120 minutes
        self::assertSame('2026-07-21 14:00:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));

        $this->scheduler->recordFailure($feed, 'timeout again');
        // 60 * 2^2 = 240 minutes
        self::assertSame('2026-07-21 16:00:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    public function testAQuietFeedsBackoffCountsFromTheOrdinaryCeiling(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 720);

        $this->scheduler->recordFailure($feed, 'timeout');

        self::assertSame('2026-07-21 16:00:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
        self::assertSame(720, $feed->getFetchIntervalMinutes());
    }

    public function testBackoffIsCappedAtSevenDays(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), 1440);
        $this->failedTimes($feed, 10);

        $this->scheduler->recordFailure($feed, 'still broken');

        $cap = $this->clock->now()->modify('+10080 minutes');
        self::assertSame($cap->format('Y-m-d H:i:s'), $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    public function testThirtiethFailureMarksFeedGone(): void
    {
        $feed = new Feed('https://example.com/feed');
        $this->failedTimes($feed, 29);

        $this->scheduler->recordFailure($feed, 'the end');

        self::assertSame(FeedStatus::Gone, $feed->getStatus());
        self::assertSame(30, $feed->getConsecutiveFailures());
        self::assertNull($feed->getNextFetchAt());
    }

    public function testLongErrorMessageIsTruncated(): void
    {
        $feed = new Feed('https://example.com/feed');

        $this->scheduler->recordFailure($feed, str_repeat('x', 5000));

        self::assertSame(1000, mb_strlen((string) $feed->getLastErrorMessage()));
    }

    public function testRecordGone(): void
    {
        $feed = new Feed('https://example.com/feed');

        $this->scheduler->recordGone($feed, 'HTTP 410 Gone');

        self::assertSame(FeedStatus::Gone, $feed->getStatus());
        self::assertNull($feed->getNextFetchAt());
        self::assertSame('HTTP 410 Gone', $feed->getLastErrorMessage());
    }

    /** A failed or gone attempt stamps lastFetchedAt, the manual-refresh cooldown, but not lastSuccessfulFetchAt. */
    public function testOnlyRecordSuccessAdvancesLastSuccessfulFetchAt(): void
    {
        $failed = new Feed('https://failed.example.com/feed');
        $this->scheduler->recordFailure($failed, 'timeout');
        self::assertNotNull($failed->getLastFetchedAt());
        self::assertNull($failed->getLastSuccessfulFetchAt());

        $gone = new Feed('https://gone.example.com/feed');
        $this->scheduler->recordGone($gone, 'HTTP 410 Gone');
        self::assertNotNull($gone->getLastFetchedAt());
        self::assertNull($gone->getLastSuccessfulFetchAt());
    }

    private function failedTimes(Feed $feed, int $failures): void
    {
        for ($attempt = 0; $attempt < $failures; ++$attempt) {
            $feed->recordFailedFetch(new \DateTimeImmutable(self::EARLIER), 'boom', 60);
        }
    }

    #[DataProvider('paces')]
    public function testAFeedPollsBetweenTheFloorAndTheCeilingOfItsKind(
        string $url,
        string $sourceFormat,
        int $floorMinutes,
        int $ceilingMinutes,
    ): void {
        $busy = self::buildFeed($url, $sourceFormat, 110);
        $quiet = self::buildFeed($url, $sourceFormat, 110);

        $this->scheduler->recordSuccess($busy, 3, PublisherWaitModel::none());
        $this->scheduler->recordSuccess($quiet, 0, PublisherWaitModel::none());

        self::assertSame($floorMinutes, $busy->getFetchIntervalMinutes());
        self::assertSame($ceilingMinutes, $quiet->getFetchIntervalMinutes());
    }

    /** @return iterable<string, array{string, string, int, int}> */
    public static function paces(): iterable
    {
        yield 'rss' => ['https://example.com/feed.xml', SourceFormat::XML, 5, 120];
        yield 'home' => ['social:mastodon:1:home', SourceFormat::MASTODON_API, 5, 15];
        yield 'trending' => ['social:mastodon:1:trending', SourceFormat::MASTODON_API, 5, 15];
        yield 'local' => ['social:lemmy:1:local', SourceFormat::LEMMY_API, 5, 15];
        yield 'all' => ['social:lemmy:1:all', SourceFormat::LEMMY_API, 5, 15];
        yield 'custom feed' => ['social:bluesky:1:feed:at://did:plc:a/b/c', SourceFormat::BLUESKY_API, 5, 120];
        yield 'list' => ['social:mastodon:1:list:7', SourceFormat::MASTODON_API, 15, 120];
        yield 'author' => ['social:bluesky:1:author:did:plc:a', SourceFormat::BLUESKY_API, 15, 120];
        yield 'tag' => ['social:mastodon:1:tag:php', SourceFormat::MASTODON_API, 15, 120];
        yield 'search' => ['social:bluesky:1:search:php', SourceFormat::BLUESKY_API, 15, 120];
    }

    public function testAQuietSocialFeedNeverPollsMoreOftenThanItsFloor(): void
    {
        $feed = self::buildFeed('social:mastodon:1:list:7', SourceFormat::MASTODON_API, 1);

        $this->scheduler->recordSuccess($feed, 0, PublisherWaitModel::none());

        self::assertSame(15, $feed->getFetchIntervalMinutes());
    }

    public function testASocialFeedsBackoffStartsFromItsFloor(): void
    {
        $feed = self::buildFeed('social:mastodon:1:list:7', SourceFormat::MASTODON_API, 1);

        $this->scheduler->recordFailure($feed, 'The Mastodon instance answered 502.');

        self::assertSame('2026-07-21 12:30:00', $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    #[DataProvider('quietCeilings')]
    public function testAQuietFeedsCeilingFollowsItsLastNewEntry(
        ?string $lastNewEntryAt,
        string $url,
        string $sourceFormat,
        int $expectedMinutes,
    ): void {
        $feed = self::buildFeed($url, $sourceFormat, 719);
        if ($lastNewEntryAt !== null) {
            $feed->recordNewEntries(new \DateTimeImmutable($lastNewEntryAt));
        }

        $this->scheduler->recordNotModified($feed, PublisherWaitModel::none());

        self::assertSame($expectedMinutes, $feed->getFetchIntervalMinutes());
    }

    /** @return iterable<string, array{string|null, string, string, int}> */
    public static function quietCeilings(): iterable
    {
        $rss = 'https://example.com/feed.xml';
        $xml = SourceFormat::XML;
        $mastodon = SourceFormat::MASTODON_API;

        yield 'never had a new entry' => [null, $rss, $xml, 120];
        yield 'exactly three days' => ['2026-07-18 12:00:00', $rss, $xml, 120];
        yield 'more than three days' => ['2026-07-18 11:59:59', $rss, $xml, 360];
        yield 'exactly seven days' => ['2026-07-14 12:00:00', $rss, $xml, 360];
        yield 'more than seven days' => ['2026-07-14 11:59:59', $rss, $xml, 720];
        yield 'a dormant social list' => ['2026-07-01 00:00:00', 'social:mastodon:1:list:7', $mastodon, 720];
        yield 'a dormant timeline' => ['2026-07-01 00:00:00', 'social:mastodon:1:home', $mastodon, 15];
    }

    public function testAQuietFeedSlowsDownStepByStep(): void
    {
        $feed = self::buildFeed('https://example.com/feed', SourceFormat::XML, 120);
        $feed->recordNewEntries(new \DateTimeImmutable('2026-07-13 12:00:00'));
        $intervals = [];

        for ($fetch = 0; $fetch < 5; ++$fetch) {
            $this->scheduler->recordNotModified($feed, PublisherWaitModel::none());
            $intervals[] = $feed->getFetchIntervalMinutes();
        }

        self::assertSame([180, 270, 405, 608, 720], $intervals);
    }

    public function testANewEntryEndsTheQuietPace(): void
    {
        $feed = self::buildFeed('https://example.com/feed', SourceFormat::XML, 720);
        $feed->recordNewEntries(new \DateTimeImmutable('2026-07-01 00:00:00'));

        $this->scheduler->recordSuccess($feed, 1, PublisherWaitModel::none());

        self::assertSame(5, $feed->getFetchIntervalMinutes());
    }

    #[DataProvider('publisherWaits')]
    public function testAFeedIsNotAskedBeforeItsPublisherAllowsIt(
        int $newEntryCount,
        PublisherWaitModel $wait,
        int $expectedInterval,
        string $expectedNextFetch,
    ): void {
        $feed = self::buildFeed('https://example.com/feed', SourceFormat::XML, 60);

        $this->scheduler->recordSuccess($feed, $newEntryCount, $wait);

        self::assertSame($expectedInterval, $feed->getFetchIntervalMinutes());
        self::assertSame($expectedNextFetch, $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    /** @return iterable<string, array{int, PublisherWaitModel, int, string}> */
    public static function publisherWaits(): iterable
    {
        yield 'fresh for longer than the floor' => [1, new PublisherWaitModel(900), 5, '2026-07-21 12:15:00'];
        yield 'fresh for less than the floor' => [1, new PublisherWaitModel(60), 5, '2026-07-21 12:05:00'];
        yield 'fresh for a year' => [1, new PublisherWaitModel(31536000), 5, '2026-07-22 12:00:00'];
        yield 'fresh for longer than an integer holds' => [
            1,
            new PublisherWaitModel(PHP_INT_MAX),
            5,
            '2026-07-22 12:00:00',
        ];
        yield 'a ttl of an hour' => [1, new PublisherWaitModel(ttlMinutes: 60), 60, '2026-07-21 13:00:00'];
        yield 'a ttl below the floor' => [1, new PublisherWaitModel(ttlMinutes: 1), 5, '2026-07-21 12:05:00'];
        yield 'a ttl of a week' => [1, new PublisherWaitModel(ttlMinutes: 10000), 1440, '2026-07-22 12:00:00'];
        yield 'nothing new, a ttl below the grown interval' => [
            0,
            new PublisherWaitModel(ttlMinutes: 60),
            90,
            '2026-07-21 13:30:00',
        ];
        yield 'nothing new, a ttl above the grown interval' => [
            0,
            new PublisherWaitModel(ttlMinutes: 240),
            240,
            '2026-07-21 16:00:00',
        ];
        yield 'fresh for longer than the ttl' => [1, new PublisherWaitModel(7200, 60), 60, '2026-07-21 14:00:00'];
    }

    #[DataProvider('notModifiedFreshness')]
    public function testANotModifiedFeedWaitsUntilItsAnswerIsStale(
        int $freshForSeconds,
        string $expectedNextFetch,
    ): void {
        $feed = self::buildFeed('https://example.com/feed', SourceFormat::XML, 60);

        $this->scheduler->recordNotModified($feed, new PublisherWaitModel($freshForSeconds));

        self::assertSame(90, $feed->getFetchIntervalMinutes());
        self::assertSame($expectedNextFetch, $feed->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    /** @return iterable<string, array{int, string}> */
    public static function notModifiedFreshness(): iterable
    {
        yield 'stale before the grown interval ends' => [60, '2026-07-21 13:30:00'];
        yield 'fresh beyond the grown interval' => [7200, '2026-07-21 14:00:00'];
    }

    private static function buildFeed(string $url, string $sourceFormat, int $intervalMinutes): Feed
    {
        $feed = new Feed($url);
        $feed->setSourceFormat($sourceFormat);
        $feed->recordSuccessfulFetch(new \DateTimeImmutable(self::EARLIER), $intervalMinutes);

        return $feed;
    }
}
