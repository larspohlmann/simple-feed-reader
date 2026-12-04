<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Social;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\SocialAccount;
use App\Entity\SocialFeed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\SocialFeedKind;
use App\Repository\RetentionRepository;
use App\Repository\RowIds;
use App\Repository\SubscriptionDisplayTitle;
use App\Repository\ThreadChainRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Subscription\Exception\AlreadySubscribedException;
use App\Service\Social\Social\Exception\NotASearchFeedException;
use App\Service\Social\Social\Exception\SearchQueryTooBroadException;
use App\Service\Social\Social\Model\PrivateFeedModel;
use App\Service\Social\Social\SearchFeedEditor;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\EntryIndexers;
use App\Tests\Support\PrivateFeedsWiring;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use App\Tests\Support\SocialRuleWiring;
use App\Tests\Support\StateMarks;
use App\Tests\Support\UserFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SearchFeedEditorTest extends DbTestCase
{
    private const string NOW = '2026-11-07 12:00:00';

    private MockClock $clock;
    private User $user;
    private RecordingSearchIndexWriter $indexWriter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock(self::NOW, 'UTC');
        $this->indexWriter = new RecordingSearchIndexWriter();
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->user = (new UserFactory($this->entityManager, $hasher))->create('search-editor@example.test');
    }

    public function testANewQueryRetargetsTheFeedInPlace(): void
    {
        $account = $this->stored(SocialAccounts::blueskyOf($this->user));
        $subscription = $this->searchFor($account, 'rss reader');
        $socialFeed = $this->socialFeedOf($subscription);
        $socialFeed->recordNewestSeen('9000');
        $this->entityManager->flush();

        $this->editor()->requery($subscription, "  feed \t reader ");

        $feed = $subscription->getFeed();
        self::assertSame(sprintf('social:bluesky:%d:search:feed reader', $account->requireId()), $feed->getUrl());
        self::assertSame('https://bsky.app/search?q=feed%20reader', $feed->getSiteUrl());
        self::assertSame('feed reader', $feed->getTitle());
        self::assertSame('feed reader', SubscriptionDisplayTitle::fromSubscription($subscription));
        self::assertSame('feed reader', $socialFeed->getRemoteId());
        self::assertNull($socialFeed->getNewestSeenId());
        self::assertEquals(new \DateTimeImmutable(self::NOW), $feed->getNextFetchAt());
        $this->entityManager->clear();
        $stored = $this->entityManager->find(SocialFeed::class, $socialFeed->requireId());
        self::assertSame('feed reader', $stored?->getRemoteId());
    }

    public function testAMastodonQueryTooBroadIsRefusedAndTheSearchStaysAsItWas(): void
    {
        $account = $this->stored(SocialAccounts::mastodonOf($this->user));
        $subscription = $this->searchFor($account, 'rss reader');

        try {
            $this->editor()->requery($subscription, '(a || b || c) (d || e || f)');
            self::fail('Mastodon cannot search nine alternatives.');
        } catch (SearchQueryTooBroadException) {
            self::assertSame('rss reader', $this->socialFeedOf($subscription)->getRemoteId());
        }
    }

    public function testACustomTitleStays(): void
    {
        $account = $this->stored(SocialAccounts::mastodonOf($this->user));
        $subscription = $this->searchFor($account, 'rss reader');
        $subscription->setCustomTitle('My readers');
        $this->entityManager->flush();

        $this->editor()->requery($subscription, 'feed reader');

        self::assertSame('My readers', $subscription->getCustomTitle());
        self::assertSame('https://mastodon.example/search?q=feed%20reader', $subscription->getFeed()->getSiteUrl());
    }

    public function testTheSameQueryChangesNothing(): void
    {
        $account = $this->stored(SocialAccounts::blueskyOf($this->user));
        $subscription = $this->searchFor($account, 'rss reader');
        $this->post($subscription, 'other', '<p>atom only</p>', null);

        $this->editor()->requery($subscription, ' rss  reader ');

        self::assertNull($subscription->getFeed()->getNextFetchAt());
        self::assertSame(['other'], $this->remainingGuids($subscription));
    }

    public function testAQueryTheAccountAlreadySearchesForIsRefused(): void
    {
        $account = $this->stored(SocialAccounts::blueskyOf($this->user));
        $subscription = $this->searchFor($account, 'rss reader');
        $this->searchFor($account, 'feed reader');

        $this->expectException(AlreadySubscribedException::class);

        $this->editor()->requery($subscription, 'feed reader');
    }

    public function testARefusedQueryLeavesTheSearchAsItWas(): void
    {
        $account = $this->stored(SocialAccounts::blueskyOf($this->user));
        $subscription = $this->searchFor($account, 'rss reader');
        $this->searchFor($account, 'feed reader');
        $this->post($subscription, 'atom', '<p>atom only</p>', null);
        $feedId = $subscription->getFeed()->requireId();

        try {
            $this->editor()->requery($subscription, 'feed reader');
            self::fail('The account already searches for that query.');
        } catch (AlreadySubscribedException) {
            $this->entityManager->clear();
            $feed = $this->entityManager->find(Feed::class, $feedId);
            self::assertNotNull($feed);
            self::assertSame(sprintf('social:bluesky:%d:search:rss reader', $account->requireId()), $feed->getUrl());
            self::assertSame('rss reader', $feed->getTitle());
            $socialFeed = SocialFeeds::repository($this->entityManager)->findOneForFeed($feed);
            self::assertSame('rss reader', $socialFeed?->getRemoteId());
            self::assertSame(['atom'], $this->remainingGuids($subscription));
        }
    }

    public function testAFeedThatIsNoSearchIsRefused(): void
    {
        $account = $this->stored(SocialAccounts::blueskyOf($this->user));
        $privateFeeds = PrivateFeedsWiring::build(self::getContainer(), $this->entityManager, $this->clock);
        $home = $privateFeeds->subscribe($account, PrivateFeedModel::timeline(SocialFeedKind::Home), []);

        $this->expectException(NotASearchFeedException::class);

        $this->editor()->requery($home, 'rss');
    }

    public function testStoredPostsNoLongerMatchingAreRemovedButFavouritesAndSavedOnesStay(): void
    {
        $account = $this->stored(SocialAccounts::blueskyOf($this->user));
        $subscription = $this->searchFor($account, 'rss');
        $this->post($subscription, 'matching', '<p>A <a href="https://example.test/">rss reader</a></p>', null);
        $gone = $this->post($subscription, 'gone', '<p>An rss gazette</p>', null)->requireId();
        $alsoGone = $this->post($subscription, 'also-gone', '<p>rss and atom</p>', null)->requireId();
        $favourite = $this->state($this->post($subscription, 'favourite', '<p>rss gazette</p>', null));
        StateMarks::markFavorite($favourite);
        $kept = $this->state($this->post($subscription, 'kept', '<p>rss gazette</p>', null));
        StateMarks::markKept($kept);
        $this->entityManager->flush();

        $this->editor()->requery($subscription, '"rss reader" -gazette');

        self::assertEqualsCanonicalizing(['favourite', 'kept', 'matching'], $this->remainingGuids($subscription));
        self::assertCount(1, $this->indexWriter->forgets);
        self::assertEqualsCanonicalizing([$gone, $alsoGone], $this->indexWriter->forgets[0]);
    }

    public function testAFeedFullOfNonMatchingPostsIsRemovedAndForgottenInBatches(): void
    {
        $account = $this->stored(SocialAccounts::blueskyOf($this->user));
        $subscription = $this->searchFor($account, 'rss');
        $fetchedAt = new \DateTimeImmutable(self::NOW);
        for ($index = 0; $index < 501; ++$index) {
            $entry = new Entry($subscription->getFeed(), 'atom-' . $index, null, 'atom', $fetchedAt, $fetchedAt);
            $entry->recordText($entry->getText()->withContentHtml('<p>atom</p>'));
            $this->entityManager->persist($entry);
        }
        $this->entityManager->flush();

        $this->editor()->requery($subscription, 'rss reader');

        self::assertSame([500, 1], array_map(\count(...), $this->indexWriter->forgets));
        self::assertSame([], $this->remainingGuids($subscription));
    }

    public function testTheAuthorIsCheckedAgainstTheStoredBlueskyProfile(): void
    {
        $account = $this->stored(SocialAccounts::blueskyOf($this->user));
        $subscription = $this->searchFor($account, 'rss');
        $this->post($subscription, 'amy', '<p>rss</p>', 'https://bsky.app/profile/amy.bsky.social');
        $this->post($subscription, 'ben', '<p>rss</p>', 'https://bsky.app/profile/ben.bsky.social');

        $this->editor()->requery($subscription, 'rss -from:@Amy.bsky.social');

        self::assertSame(['ben'], $this->remainingGuids($subscription));
    }

    public function testABlueskyAuthorIsAlsoKnownByTheDidInThePostsAddress(): void
    {
        $account = $this->stored(SocialAccounts::blueskyOf($this->user));
        $subscription = $this->searchFor($account, 'rss');
        $amy = 'at://did:plc:amy/app.bsky.feed.post/1';
        $this->post($subscription, $amy, '<p>rss</p>', 'https://bsky.app/profile/amy-renamed.bsky.social');
        $ben = 'at://did:plc:ben/app.bsky.feed.post/2';
        $this->post($subscription, $ben, '<p>rss</p>', 'https://bsky.app/profile/ben.bsky.social');

        $this->editor()->requery($subscription, 'rss from:did:plc:amy');

        self::assertSame([$amy], $this->remainingGuids($subscription));
    }

    public function testAMastodonAuthorMatchesInFullAndALocalOneByUserNameAlone(): void
    {
        $account = $this->stored(SocialAccounts::mastodonOf($this->user));
        $subscription = $this->searchFor($account, 'rss');
        $this->post($subscription, 'local', '<p>rss</p>', 'https://mastodon.example/@amy');
        $this->post($subscription, 'remote', '<p>rss</p>', 'https://other.example/@amy');
        $this->post($subscription, 'remote-ben', '<p>rss</p>', 'https://other.example/users/ben');
        $this->post($subscription, 'local-cy', '<p>rss</p>', 'https://mastodon.example/@cy');

        $this->editor()->requery($subscription, 'rss -from:amy -from:ben@other.example -from:cy@mastodon.example');

        self::assertSame(['remote'], $this->remainingGuids($subscription));
    }

    public function testRequeryingALemmySearchRemovesThePostsThatNoLongerMatch(): void
    {
        $account = $this->stored(SocialAccounts::lemmyOf($this->user));
        $subscription = $this->searchFor($account, 'rss reader');
        $this->post($subscription, 'https://lemmy.example/post/1', '<p>news</p>', null, 'rss reader');
        $this->post($subscription, 'https://lemmy.example/post/2', '<p>news</p>', null, 'atom feeds');

        $this->editor()->requery($subscription, 'atom');

        self::assertSame(
            sprintf('social:lemmy:%d:search:atom', $account->requireId()),
            $subscription->getFeed()->getUrl(),
        );
        self::assertSame(['https://lemmy.example/post/2'], $this->remainingGuids($subscription));
    }

    public function testRequeryingALemmySearchToAQueryWithoutATermIsRefused(): void
    {
        $account = $this->stored(SocialAccounts::lemmyOf($this->user));
        $subscription = $this->searchFor($account, 'rss');
        $this->post($subscription, 'https://lemmy.example/post/1', '<p>news</p>', null, 'rss reader');

        try {
            $this->editor()->requery($subscription, '-gazette');
            self::fail('A Lemmy query without a term must be refused.');
        } catch (SearchQueryTooBroadException) {
            self::assertSame(
                sprintf('social:lemmy:%d:search:rss', $account->requireId()),
                $subscription->getFeed()->getUrl(),
            );
            self::assertSame(['https://lemmy.example/post/1'], $this->remainingGuids($subscription));
        }
    }

    private function editor(): SearchFeedEditor
    {
        return new SearchFeedEditor(
            SocialFeeds::repository($this->entityManager),
            new RetentionRepository(
                $this->entityManager,
                new ThreadChainRepository($this->entityManager, new RowIds($this->entityManager)),
            ),
            EntryIndexers::with($this->indexWriter),
            $this->entityManager,
            new NaiveUtcClock($this->clock),
            SocialRuleWiring::privateFeedRules(),
        );
    }

    private function stored(SocialAccount $account): SocialAccount
    {
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function searchFor(SocialAccount $account, string $query): Subscription
    {
        $privateFeeds = PrivateFeedsWiring::build(self::getContainer(), $this->entityManager, $this->clock);

        return $privateFeeds->subscribe($account, PrivateFeedModel::search($query), []);
    }

    private function socialFeedOf(Subscription $subscription): SocialFeed
    {
        $socialFeed = SocialFeeds::repository($this->entityManager)->findOneForFeed($subscription->getFeed());
        self::assertNotNull($socialFeed);

        return $socialFeed;
    }

    private function post(
        Subscription $subscription,
        string $guid,
        string $contentHtml,
        ?string $authorUrl,
        ?string $title = null,
    ): Entry {
        $fetchedAt = new \DateTimeImmutable(self::NOW);
        $entry = new Entry($subscription->getFeed(), $guid, null, $title ?? $guid, $fetchedAt, $fetchedAt);
        $entry->recordText($entry->getText()->withContentHtml($contentHtml));
        $entry->setAuthor(new EntryAuthor('Someone', $authorUrl));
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

    /** @return list<string> */
    private function remainingGuids(Subscription $subscription): array
    {
        $this->entityManager->clear();
        $entries = $this->entityManager->getRepository(Entry::class)
            ->findBy(['feed' => $subscription->getFeed()->requireId()]);

        return array_map(static fn (Entry $entry): string => $entry->getGuid(), $entries);
    }
}
