<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky;

use App\Entity\Feed;
use App\Entity\SocialFeed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\SocialFeedKind;
use App\Enum\SourceFormat;
use App\Repository\FeedRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Social\Bluesky\BlueskyProfilePictures;
use App\Service\Social\Bluesky\Model\HiddenProfileModel;
use App\Service\Social\Bluesky\Model\ProfileVisibilityModel;
use App\Service\Social\Bluesky\ProfileVisibilityCache;
use App\Service\Social\BlueskyPost\AppViewClient;
use App\Service\Social\Social\Model\ProfileCallBudgetModel;
use App\Service\Social\Social\Model\ProfileImageSweepReportModel;
use App\Service\Social\Social\ProfileImageSweep;
use App\Tests\DbTestCase;
use App\Tests\Support\BlueskyProfiles;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use App\Tests\Support\StubFeedFetcher;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class BlueskyProfilePicturesTest extends DbTestCase
{
    private const string GET_PROFILES = 'https://public.api.bsky.app/xrpc/app.bsky.actor.getProfiles';
    private const string NOW = '2026-10-12 12:00:00';

    private StubFeedFetcher $fetcher;
    private MockClock $clock;
    private ?HostThrottle $throttle = null;
    private ?User $subscriber = null;
    private ProfileVisibilityCache $profileVisibility;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fetcher = new StubFeedFetcher();
        $this->clock = new MockClock(self::NOW, 'UTC');
        $this->profileVisibility = new ProfileVisibilityCache(new ArrayAdapter());
    }

    public function testItStoresEachProfilesAvatarAndStampsTheCheck(): void
    {
        $alice = $this->profileFeed('alice.bsky.social');
        $bob = $this->profileFeed('did:plc:bob');
        $this->answer(['alice.bsky.social', 'did:plc:bob'], [
            ['did' => 'did:plc:alice', 'handle' => 'Alice.bsky.social', 'avatar' => 'https://cdn.example/alice.jpg'],
            ['did' => 'did:plc:bob', 'handle' => 'bob.bsky.social', 'avatar' => 'https://cdn.example/bob.jpg'],
        ]);

        $report = $this->sweep(1);

        self::assertSame('https://cdn.example/alice.jpg', $alice->getImageUrl());
        self::assertSame('https://cdn.example/bob.jpg', $bob->getImageUrl());
        self::assertSame(self::NOW, $alice->getImageCheckedAt()?->format('Y-m-d H:i:s'));
        self::assertSame(2, $report->checked);
        self::assertSame(2, $report->changed);
    }

    public function testItAsksForAtMostAPageOfActorsPerCall(): void
    {
        $handles = array_map(static fn (int $index): string => sprintf('user%02d.bsky.social', $index), range(1, 26));
        foreach ($handles as $handle) {
            $this->profileFeed($handle);
        }
        $this->answer(\array_slice($handles, 0, 25), []);
        $this->answer(\array_slice($handles, 25), []);

        $report = $this->sweep(2);

        self::assertCount(2, $this->fetcher->fetchedUrls);
        self::assertSame(2, $report->calls);
    }

    public function testTheBudgetCapsTheCalls(): void
    {
        $handles = array_map(static fn (int $index): string => sprintf('user%02d.bsky.social', $index), range(1, 26));
        $feeds = array_map($this->profileFeed(...), $handles);
        $this->answer(\array_slice($handles, 0, 25), []);

        $report = $this->sweep(1);

        self::assertCount(1, $this->fetcher->fetchedUrls);
        self::assertSame(25, $report->checked);
        self::assertNull($feeds[25]->getImageCheckedAt());
    }

    public function testAnEmptyBudgetAsksNothing(): void
    {
        $this->profileFeed('alice.bsky.social');

        $this->sweep(0);

        self::assertSame([], $this->fetcher->fetchedUrls);
    }

    public function testAPictureCheckedWithinTheWeekIsNotAskedForAgain(): void
    {
        $fresh = $this->profileFeed('fresh.bsky.social', '2026-10-06 12:00:00');
        $stale = $this->profileFeed('stale.bsky.social', '2026-10-04 12:00:00');
        $this->answer(['stale.bsky.social'], [
            ['did' => 'did:plc:stale', 'handle' => 'stale.bsky.social', 'avatar' => 'https://cdn.example/new.jpg'],
        ]);

        $this->sweep(1);

        self::assertSame('2026-10-06 12:00:00', $fresh->getImageCheckedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('https://cdn.example/new.jpg', $stale->getImageUrl());
    }

    public function testAnAvatarThatIsNoWebUrlOrTooLongIsStoredAsNone(): void
    {
        $script = $this->profileFeed('script.bsky.social', null, 'https://cdn.example/old.jpg');
        $long = $this->profileFeed('long.bsky.social', null, 'https://cdn.example/old.jpg');
        $this->answer(['script.bsky.social', 'long.bsky.social'], [
            ['did' => 'did:plc:script', 'handle' => 'script.bsky.social', 'avatar' => 'javascript:alert(1)'],
            [
                'did' => 'did:plc:long',
                'handle' => 'long.bsky.social',
                'avatar' => 'https://cdn.example/' . str_repeat('a', 2048),
            ],
        ]);

        $this->sweep(1);

        self::assertNull($script->getImageUrl());
        self::assertNull($long->getImageUrl());
    }

    public function testAProfileThatRemovedItsAvatarLosesThePicture(): void
    {
        $feed = $this->profileFeed('plain.bsky.social', null, 'https://cdn.example/old.jpg');
        $this->answer(['plain.bsky.social'], [['did' => 'did:plc:plain', 'handle' => 'plain.bsky.social']]);

        $this->sweep(1);

        self::assertNull($feed->getImageUrl());
    }

    public function testAnUnknownProfileKeepsItsPictureButIsStamped(): void
    {
        $feed = $this->profileFeed('gone.bsky.social', null, 'https://cdn.example/old.jpg');
        $this->answer(['gone.bsky.social'], []);

        $this->sweep(1);

        self::assertSame('https://cdn.example/old.jpg', $feed->getImageUrl());
        self::assertNotNull($feed->getImageCheckedAt());
    }

    public function testAnUnreachableAppViewStampsNothing(): void
    {
        $feed = $this->profileFeed('alice.bsky.social');
        $failure = new FeedUnreachableException('timeout');
        $this->fetcher->willThrow(self::GET_PROFILES . '?actors=alice.bsky.social', $failure);

        $report = $this->sweep(1);

        self::assertNull($feed->getImageCheckedAt());
        self::assertSame(0, $report->checked);
        self::assertSame(1, $report->calls);
    }

    public function testAThrottledAppViewOnAnEmptyBudgetIsNothingDue(): void
    {
        $this->profileFeed('alice.bsky.social');
        $this->throttle()->record(self::GET_PROFILES, 60);
        $feeds = $this->entityManager->getRepository(Feed::class);
        self::assertInstanceOf(FeedRepository::class, $feeds);
        $source = new BlueskyProfilePictures(
            $feeds,
            new AppViewClient($this->fetcher, $this->throttle()),
            new NullLogger(),
            $this->profileVisibility,
        );
        $sweep = new ProfileImageSweep([$source], $this->entityManager, new NaiveUtcClock($this->clock));

        $report = $sweep->sweep(ProfileCallBudgetModel::calls(0));

        self::assertSame(RunVerdict::NothingDue, $report->runVerdict());
    }

    public function testAnUnthrottledAppViewOnAnEmptyBudgetIsOutOfTime(): void
    {
        $this->profileFeed('alice.bsky.social');
        $feeds = $this->entityManager->getRepository(Feed::class);
        self::assertInstanceOf(FeedRepository::class, $feeds);
        $source = new BlueskyProfilePictures(
            $feeds,
            new AppViewClient($this->fetcher, $this->throttle()),
            new NullLogger(),
            $this->profileVisibility,
        );
        $sweep = new ProfileImageSweep([$source], $this->entityManager, new NaiveUtcClock($this->clock));

        $report = $sweep->sweep(ProfileCallBudgetModel::calls(0));

        self::assertSame(RunVerdict::OutOfTime, $report->runVerdict());
    }

    public function testAThrottledAppViewIsNotAsked(): void
    {
        $this->profileFeed('alice.bsky.social');
        $this->throttle()->record(self::GET_PROFILES, 60);

        self::assertSame(0, $this->sweep(1)->checked);
        self::assertSame([], $this->fetcher->fetchedUrls);
    }

    public function testAnUnreachableAppViewEndsThePassAndIsLogged(): void
    {
        $handles = array_map(static fn (int $index): string => sprintf('user%02d.bsky.social', $index), range(1, 26));
        array_map($this->profileFeed(...), $handles);
        $this->fetcher->willThrowForEverythingElse(new FeedUnreachableException('timeout'));
        $logger = new RecordingLogger();

        $this->sweep(2, $logger);

        self::assertCount(1, $this->fetcher->fetchedUrls);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertInstanceOf(FeedUnreachableException::class, $logger->records[0]['context']['exception']);
    }

    public function testTheCheckIsStored(): void
    {
        $feed = $this->profileFeed('alice.bsky.social');
        $this->answer(['alice.bsky.social'], [
            ['did' => 'did:plc:alice', 'handle' => 'alice.bsky.social', 'avatar' => 'https://cdn.example/a.jpg'],
        ]);

        $this->sweep(1);
        $this->entityManager->clear();

        $stored = $this->entityManager->find(Feed::class, $feed->requireId());
        self::assertSame('https://cdn.example/a.jpg', $stored?->getImageUrl());
    }

    public function testTwoFeedsOfOneActorAskForItOnce(): void
    {
        $first = $this->profileFeed('alice.bsky.social');
        $second = new Feed('https://bsky.app/profile/alice.bsky.social/rss/');
        $this->persistSubscribed($second);
        $this->answer(['alice.bsky.social'], [
            ['did' => 'did:plc:alice', 'handle' => 'alice.bsky.social', 'avatar' => 'https://cdn.example/a.jpg'],
        ]);

        $this->sweep(1);

        self::assertSame('https://cdn.example/a.jpg', $first->getImageUrl());
        self::assertSame('https://cdn.example/a.jpg', $second->getImageUrl());
    }

    public function testAnAuthorFeedIsPicturedByTheDidItReads(): void
    {
        $author = new Feed('social:bluesky:1:author:did:plc:rusty');
        $author->setSourceFormat(SourceFormat::BLUESKY_API);
        $subscriber = $this->persistSubscribed($author)->getUser();
        $account = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($subscriber));
        SocialFeeds::persisted(
            $this->entityManager,
            new SocialFeed($account, $author, SocialFeedKind::Author, 'did:plc:rusty'),
        );
        $this->answer(['did:plc:rusty'], [
            ['did' => 'did:plc:rusty', 'handle' => 'rusty.bsky.social', 'avatar' => 'https://cdn.example/rusty.jpg'],
        ]);

        $this->sweep(1);

        self::assertSame('https://cdn.example/rusty.jpg', $author->getImageUrl());
    }

    public function testAnUnchangedOrUnknownPictureCountsAsCheckedButNotChanged(): void
    {
        $this->profileFeed('same.bsky.social', null, 'https://cdn.example/same.jpg');
        $this->profileFeed('gone.bsky.social', null, 'https://cdn.example/gone.jpg');
        $this->answer(['same.bsky.social', 'gone.bsky.social'], [
            ['did' => 'did:plc:same', 'handle' => 'same.bsky.social', 'avatar' => 'https://cdn.example/same.jpg'],
        ]);

        $report = $this->sweep(1);

        self::assertSame(2, $report->checked);
        self::assertSame(0, $report->changed);
    }

    public function testABatchTheAppViewRefusesIsSetAsideAndTheNextBatchIsAsked(): void
    {
        $handles = array_map(static fn (int $index): string => sprintf('user%02d.bsky.social', $index), range(1, 26));
        $feeds = array_map($this->profileFeed(...), $handles);
        $refusal = new FeedUnreachableException('400', 400);
        $this->fetcher->willThrow(self::profilesUrl(\array_slice($handles, 0, 25)), $refusal);
        $this->answer(\array_slice($handles, 25), []);

        $logger = new RecordingLogger();

        $report = $this->sweep(2, $logger);

        self::assertCount(2, $this->fetcher->fetchedUrls);
        self::assertSame(0, $report->changed);
        self::assertSame($refusal, $logger->records[0]['context']['exception']);
        self::assertSame(self::NOW, $feeds[0]->getImageCheckedAt()?->format('Y-m-d H:i:s'));
        self::assertSame(self::NOW, $feeds[25]->getImageCheckedAt()?->format('Y-m-d H:i:s'));
        self::assertSame(26, $report->checked);
    }

    public function testAMalformedAnswerSetsTheBatchAside(): void
    {
        $feed = $this->profileFeed('alice.bsky.social');
        $this->fetcher->willReturnBody(self::profilesUrl(['alice.bsky.social']), '{"posts":[]}');

        $this->sweep(1);

        self::assertNotNull($feed->getImageCheckedAt());
    }

    public function testAnActorThatIsNoHandleOrDidIsNeverAsked(): void
    {
        $odd = $this->profileFeed('some%20name');
        $alice = $this->profileFeed('alice.bsky.social');
        $this->answer(['alice.bsky.social'], [
            ['did' => 'did:plc:alice', 'handle' => 'alice.bsky.social', 'avatar' => 'https://cdn.example/a.jpg'],
        ]);

        $this->sweep(1);

        self::assertSame([self::profilesUrl(['alice.bsky.social'])], $this->fetcher->fetchedUrls);
        self::assertNotNull($odd->getImageCheckedAt());
        self::assertSame('https://cdn.example/a.jpg', $alice->getImageUrl());
    }

    /**
     * @param list<string>                     $actors
     * @param list<array<string, mixed>>       $profiles
     */
    private function answer(array $actors, array $profiles): void
    {
        $this->fetcher->willReturnBody(
            self::profilesUrl($actors),
            json_encode(['profiles' => $profiles], \JSON_THROW_ON_ERROR),
        );
    }

    public function testTheVerdictsOfTheProfilesAskedAreRemembered(): void
    {
        $this->profileFeed('rusty.bsky.social');
        $this->profileFeed('did:plc:bob');
        $this->answer(['rusty.bsky.social', 'did:plc:bob'], [
            [
                'did' => BlueskyProfiles::RUSTY,
                'handle' => 'rusty.bsky.social',
                'displayName' => 'Rusty',
                'labels' => [['src' => BlueskyProfiles::RUSTY, 'val' => '!no-unauthenticated']],
            ],
            ['did' => 'did:plc:bob', 'handle' => 'bob.bsky.social'],
        ]);

        $this->sweep(1);

        self::assertEquals(
            [
                'rusty.bsky.social' => ProfileVisibilityModel::hiddenProfile(
                    new HiddenProfileModel(BlueskyProfiles::RUSTY, 'Rusty'),
                ),
                'did:plc:bob' => ProfileVisibilityModel::publicProfile(),
            ],
            $this->profileVisibility->readVisibilities(['rusty.bsky.social', 'did:plc:bob']),
        );
    }

    private function sweep(int $calls, LoggerInterface $logger = new NullLogger()): ProfileImageSweepReportModel
    {
        $feeds = $this->entityManager->getRepository(Feed::class);
        self::assertInstanceOf(FeedRepository::class, $feeds);

        $source = new BlueskyProfilePictures(
            $feeds,
            new AppViewClient($this->fetcher, $this->throttle()),
            $logger,
            $this->profileVisibility,
        );
        $report = $source->refresh(ProfileCallBudgetModel::calls($calls), $this->clock->now());
        $this->entityManager->flush();

        return $report;
    }

    /** @param list<string> $actors */
    private static function profilesUrl(array $actors): string
    {
        $pairs = array_map(static fn (string $actor): string => 'actors=' . rawurlencode($actor), $actors);

        return self::GET_PROFILES . '?' . implode('&', $pairs);
    }

    public function testAFeedNobodySubscribesToIsNeverAsked(): void
    {
        $orphan = new Feed('https://bsky.app/profile/orphan.bsky.social/rss');
        $this->entityManager->persist($orphan);
        $this->entityManager->flush();

        $this->sweep(1);

        self::assertSame([], $this->fetcher->fetchedUrls);
    }

    private function persistSubscribed(Feed $feed): Subscription
    {
        $this->subscriber ??= new User('profile-image-sweep@example.com', $this->clock->now());
        $this->entityManager->persist($this->subscriber);
        $this->entityManager->persist($feed);
        $subscription = new Subscription($this->subscriber, $feed, $this->clock->now());
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    private function throttle(): HostThrottle
    {
        return $this->throttle ??= new HostThrottle(new ArrayAdapter(clock: $this->clock), $this->clock);
    }

    private function profileFeed(string $actor, ?string $checkedAt = null, ?string $imageUrl = null): Feed
    {
        $feed = new Feed('https://bsky.app/profile/' . $actor . '/rss');
        $feed->setImageUrl($imageUrl);
        if (null !== $checkedAt) {
            $feed->recordImageCheck($feed->getImageUrl(), new \DateTimeImmutable($checkedAt));
        }
        $this->persistSubscribed($feed);

        return $feed;
    }
}
