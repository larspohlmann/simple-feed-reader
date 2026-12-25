<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\SocialAccount;
use App\Entity\SocialFeed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\SocialFeedKind;
use App\Enum\SocialNetwork;
use App\Service\Social\Social\Model\PrivateFeedModel;
use App\Service\Social\Social\Model\StoredPostModel;
use App\Tests\DbTestCase;
use App\Tests\Support\BlueskyProfiles;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\ProfileFeedSubscriptions;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use App\Tests\Support\StateMarks;
use App\Tests\Support\UserFactory;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SocialFeedRepositoryTest extends DbTestCase
{
    use NamesLabels;

    private const string AMY = 'https://bsky.app/profile/amy.bsky.social';
    private const string FETCHED_AT = '2026-11-07 10:00:00';
    private const string WRITERS = 'at://did:plc:alice/app.bsky.graph.list/3l1';

    private User $user;
    private SocialAccount $account;
    private int $feedCount = 0;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->user = (new UserFactory($this->entityManager, $hasher))->create('social-feeds@example.test');
        $this->account = SocialFeeds::persistedAccount(
            $this->entityManager,
            SocialAccounts::blueskyOf($this->user),
        );
    }

    public function testAHomeFeedIsFoundByItsEmptyRemoteId(): void
    {
        $home = $this->socialFeed($this->account, SocialFeedKind::Home, '');

        self::assertSame($home, SocialFeeds::repository($this->entityManager)
            ->findOneFor($this->account, SocialFeedKind::Home, ''));
        self::assertSame('', $home->getRemoteId());
        self::assertNull(SocialFeeds::repository($this->entityManager)
            ->findOneFor($this->account, SocialFeedKind::UserList, ''));
    }

    public function testAnotherAccountsHomeIsNeverFound(): void
    {
        $other = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->user));
        $this->socialFeed($other, SocialFeedKind::Home, '');

        self::assertNull(SocialFeeds::repository($this->entityManager)
            ->findOneFor($this->account, SocialFeedKind::Home, ''));
    }

    public function testASecondHomeFeedOfTheSameAccountIsRefusedByTheDatabase(): void
    {
        $this->socialFeed($this->account, SocialFeedKind::Home, '');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->socialFeed($this->account, SocialFeedKind::Home, '');
    }

    public function testAListIsFoundByItsRemoteId(): void
    {
        $list = $this->socialFeed($this->account, SocialFeedKind::UserList, self::WRITERS);

        $found = SocialFeeds::repository($this->entityManager)
            ->findOneFor($this->account, SocialFeedKind::UserList, self::WRITERS);

        self::assertSame($list, $found);
        self::assertSame(self::WRITERS, $list->getRemoteId());
    }

    public function testPrivateFeedsAreLoadedByTheirFeedIdsWithTheirAccountsInOneQuery(): void
    {
        $home = $this->socialFeed($this->account, SocialFeedKind::Home, '');
        $list = $this->socialFeed($this->account, SocialFeedKind::UserList, self::WRITERS);
        $homeFeedId = $home->getFeed()->requireId();
        $listFeedId = $list->getFeed()->requireId();
        $this->entityManager->clear();
        $recorder = $this->recorder();

        $found = SocialFeeds::repository($this->entityManager)->findWithAccountByFeedIds([$listFeedId, $homeFeedId]);
        ksort($found);

        self::assertSame([$homeFeedId, $listFeedId], array_keys($found));
        self::assertSame(self::WRITERS, $found[$listFeedId]->getRemoteId());
        self::assertSame(SocialNetwork::Bluesky, $found[$homeFeedId]->getSocialAccount()->getNetwork());
        self::assertCount(1, $recorder->queries());
    }

    public function testNoFeedIdsAskNothing(): void
    {
        $recorder = $this->recorder();

        self::assertSame([], SocialFeeds::repository($this->entityManager)->findWithAccountByFeedIds([]));
        self::assertSame([], $recorder->queries());
    }

    private function recorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        return $recorder;
    }

    public function testAnAccountsFeedsAndSubscriptionsAreItsOwnOnly(): void
    {
        $other = SocialFeeds::persistedAccount(
            $this->entityManager,
            SocialAccounts::mastodonOf($this->user),
        );
        $home = $this->socialFeed($this->account, SocialFeedKind::Home, '');
        $theirs = $this->socialFeed($other, SocialFeedKind::Home, '');
        $own = $this->subscribe($home);
        $this->subscribe($theirs);
        $profileFeeds = new ProfileFeedSubscriptions($this->entityManager);
        $profileFeeds->subscribe($this->user, 'https://bsky.app/profile/did:plc:bob/rss');

        self::assertSame([$own], SocialFeeds::repository($this->entityManager)->findSubscriptions($this->account));
        self::assertSame([$home], SocialFeeds::repository($this->entityManager)->findAllForAccount($this->account));
    }

    public function testSubscribedCollectionsAreTheAccountsOwnSubscribedOnesOnly(): void
    {
        $other = SocialFeeds::persistedAccount(
            $this->entityManager,
            SocialAccounts::mastodonOf($this->user),
        );
        $home = $this->subscribe($this->socialFeed($this->account, SocialFeedKind::Home, ''));
        $writers = $this->subscribe($this->socialFeed($this->account, SocialFeedKind::UserList, self::WRITERS));
        $this->socialFeed($this->account, SocialFeedKind::CustomFeed, 'at://did:plc:x/app.bsky.feed.generator/news');
        $this->subscribe($this->socialFeed($other, SocialFeedKind::Home, ''));

        self::assertSame(
            [
                ['kind' => SocialFeedKind::Home, 'remoteId' => '', 'subscriptionId' => $home->requireId()],
                [
                    'kind' => SocialFeedKind::UserList,
                    'remoteId' => self::WRITERS,
                    'subscriptionId' => $writers->requireId(),
                ],
            ],
            SocialFeeds::repository($this->entityManager)->findSubscribedCollections($this->account),
        );
    }

    public function testSubscribedCollectionsAreNarrowedToTheAskedKinds(): void
    {
        $this->subscribe($this->socialFeed($this->account, SocialFeedKind::Home, ''));
        $writers = $this->subscribe($this->socialFeed($this->account, SocialFeedKind::UserList, self::WRITERS));

        self::assertSame(
            [
                [
                    'kind' => SocialFeedKind::UserList,
                    'remoteId' => self::WRITERS,
                    'subscriptionId' => $writers->requireId(),
                ],
            ],
            SocialFeeds::repository($this->entityManager)
                ->findSubscribedCollectionsByKinds(
                    $this->account,
                    [SocialFeedKind::UserList, SocialFeedKind::CustomFeed],
                ),
        );
    }

    public function testAnotherUsersSubscriptionToTheAccountsFeedIsNotTheAccountsOwn(): void
    {
        $home = $this->socialFeed($this->account, SocialFeedKind::Home, '');
        $own = $this->subscribe($home);
        $this->subscribeAs($this->stranger(), $home);

        self::assertSame([$own], SocialFeeds::repository($this->entityManager)->findSubscriptions($this->account));
        self::assertSame(
            [['kind' => SocialFeedKind::Home, 'remoteId' => '', 'subscriptionId' => $own->requireId()]],
            SocialFeeds::repository($this->entityManager)->findSubscribedCollections($this->account),
        );
    }

    public function testAnAuthorSubscriptionIsFoundThroughAnyOfTheUsersAccountsWhateverItsStatus(): void
    {
        $second = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::secondBlueskyOf($this->user));
        $second->markNeedsReconnect();
        $own = $this->subscribe($this->socialFeed($second, SocialFeedKind::Author, BlueskyProfiles::RUSTY));

        self::assertSame($own, SocialFeeds::repository($this->entityManager)
            ->findSubscriptionFor($this->account, self::rusty()));
    }

    public function testTwoAuthorFeedsOfOneProfileFindTheEarlierSubscription(): void
    {
        $second = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::secondBlueskyOf($this->user));
        $earlier = $this->subscribe($this->socialFeed($this->account, SocialFeedKind::Author, BlueskyProfiles::RUSTY));
        $this->subscribe($this->socialFeed($second, SocialFeedKind::Author, BlueskyProfiles::RUSTY));

        self::assertSame($earlier, SocialFeeds::repository($this->entityManager)
            ->findSubscriptionFor($this->account, self::rusty()));
    }

    public function testOnlyTheUsersOwnSubscriptionToAnAuthorFeedOfTheirsCounts(): void
    {
        $stranger = $this->stranger();
        $strangerAccount = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($stranger));
        $usersAuthorFeed = $this->socialFeed($this->account, SocialFeedKind::Author, BlueskyProfiles::RUSTY);
        $this->subscribeAs($stranger, $usersAuthorFeed);
        $this->subscribe($this->socialFeed($strangerAccount, SocialFeedKind::Author, BlueskyProfiles::RUSTY));
        $this->subscribe($this->socialFeed($this->account, SocialFeedKind::Author, 'did:plc:someone-else'));
        $this->subscribe($this->socialFeed($this->account, SocialFeedKind::UserList, BlueskyProfiles::RUSTY));

        self::assertNull(SocialFeeds::repository($this->entityManager)
            ->findSubscriptionFor($this->account, self::rusty()));
    }

    public function testAnotherUsersOwnAuthorFeedOfTheProfileIsNotTheUsers(): void
    {
        $stranger = $this->stranger();
        $strangerAccount = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($stranger));
        $strangersAuthorFeed = $this->socialFeed($strangerAccount, SocialFeedKind::Author, BlueskyProfiles::RUSTY);
        $this->subscribeAs($stranger, $strangersAuthorFeed);

        self::assertNull(SocialFeeds::repository($this->entityManager)
            ->findSubscriptionFor($this->account, self::rusty()));
    }

    public function testThePageNewestIdIsKeptAndAnEmptyPageKeepsTheLastOne(): void
    {
        $home = $this->socialFeed($this->account, SocialFeedKind::Home, '');

        $home->recordNewestSeen('109');
        $home->recordNewestSeen(null);

        self::assertSame('109', $home->getNewestSeenId());
    }

    public function testDeletingTheAccountRemovesItsSocialFeeds(): void
    {
        $this->socialFeed($this->account, SocialFeedKind::Home, '');
        $accountId = $this->account->requireId();

        $this->entityManager->remove($this->account);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame([], $this->entityManager->getRepository(SocialFeed::class)->findAll());
        self::assertNull($this->entityManager->find(SocialAccount::class, $accountId));
    }

    public function testDeletingTheFeedRemovesItsSocialFeed(): void
    {
        $home = $this->socialFeed($this->account, SocialFeedKind::Home, '');

        $this->entityManager->remove($home->getFeed());
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame([], $this->entityManager->getRepository(SocialFeed::class)->findAll());
    }

    public function testAPrivateFeedIsFoundByItsFeedAndAnOrdinaryFeedIsNot(): void
    {
        $home = $this->socialFeed($this->account, SocialFeedKind::Home, '');
        $ordinary = new Feed('https://example.com/ordinary.xml');
        $this->entityManager->persist($ordinary);
        $this->entityManager->flush();

        self::assertSame($home, SocialFeeds::repository($this->entityManager)->findOneForFeed($home->getFeed()));
        self::assertNull(SocialFeeds::repository($this->entityManager)->findOneForFeed($ordinary));
    }

    public function testTheUnprotectedPostsOfAFeedCarryTheirTextAndAuthorPage(): void
    {
        $search = $this->socialFeed($this->account, SocialFeedKind::Search, 'rss');
        $plain = $this->post($search->getFeed(), 'plain', '<p>rss reader</p>', self::AMY);
        $read = $this->post($search->getFeed(), 'read', null, null);
        $readState = new EntryState($this->user, $read);
        $readState->hide(new \DateTimeImmutable(self::FETCHED_AT));
        $this->entityManager->persist($readState);
        $elsewhere = $this->socialFeed($this->account, SocialFeedKind::Search, 'atom');
        $this->post($elsewhere->getFeed(), 'elsewhere', '<p>atom</p>', null);
        $this->entityManager->flush();

        $posts = SocialFeeds::repository($this->entityManager)->unprotectedPostsAfter($search, 0);

        self::assertEquals(
            [
                new StoredPostModel($plain->requireId(), 'plain', 'Title plain', '<p>rss reader</p>', self::AMY),
                new StoredPostModel($read->requireId(), 'read', 'Title read', null, null),
            ],
            $posts,
        );
    }

    public function testOnlyAFavouritedOrKeptPostIsProtected(): void
    {
        $search = $this->socialFeed($this->account, SocialFeedKind::Search, 'rss');
        $favourite = new EntryState($this->user, $this->post($search->getFeed(), 'favourite', null, null));
        StateMarks::markFavorite($favourite);
        $kept = new EntryState($this->user, $this->post($search->getFeed(), 'kept', null, null));
        StateMarks::markKept($kept);
        $this->entityManager->persist($favourite);
        $this->entityManager->persist($kept);
        $shared = $this->post($search->getFeed(), 'shared', null, null);
        $markedAt = new \DateTimeImmutable(self::FETCHED_AT);
        $this->entityManager->persist(new EntryShare($this->user, $shared, $markedAt));
        $labelled = $this->post($search->getFeed(), 'labelled', null, null);
        $this->attachLabel($this->labelNamed($this->user, 'Work'), $labelled);

        $posts = SocialFeeds::repository($this->entityManager)->unprotectedPostsAfter($search, 0);

        self::assertSame(
            [$shared->requireId(), $labelled->requireId()],
            array_map(static fn (StoredPostModel $post): int => $post->entryId, $posts),
        );
    }

    public function testTheUnprotectedPostsArePagedByEntryId(): void
    {
        $search = $this->socialFeed($this->account, SocialFeedKind::Search, 'rss');
        $first = $this->post($search->getFeed(), 'first', null, null);
        $second = $this->post($search->getFeed(), 'second', null, null);
        $third = $this->post($search->getFeed(), 'third', null, null);

        $posts = SocialFeeds::repository($this->entityManager)->unprotectedPostsAfter($search, $first->requireId());

        self::assertSame(
            [$second->requireId(), $third->requireId()],
            array_map(static fn (StoredPostModel $post): int => $post->entryId, $posts),
        );
    }

    public function testAThreadContinuationIsNoPostOfItsOwn(): void
    {
        $search = $this->socialFeed($this->account, SocialFeedKind::Search, 'rss');
        $root = $this->post($search->getFeed(), 'root', null, null);
        $continuation = $this->post($search->getFeed(), 'continuation', null, null);
        $continuation->setParent($root);
        $this->entityManager->flush();

        $posts = SocialFeeds::repository($this->entityManager)->unprotectedPostsAfter($search, 0);

        self::assertSame(
            [$root->requireId()],
            array_map(static fn (StoredPostModel $post): int => $post->entryId, $posts),
        );
    }

    public function testTheUnprotectedPostsComeAtMostFiveHundredAtATime(): void
    {
        $search = $this->socialFeed($this->account, SocialFeedKind::Search, 'rss');
        $fetchedAt = new \DateTimeImmutable(self::FETCHED_AT);
        for ($index = 0; $index < 501; ++$index) {
            $post = new Entry($search->getFeed(), 'post-' . $index, null, 'Post', $fetchedAt, $fetchedAt);
            $this->entityManager->persist($post);
        }
        $this->entityManager->flush();
        $socialFeeds = SocialFeeds::repository($this->entityManager);

        $firstBatch = $socialFeeds->unprotectedPostsAfter($search, 0);
        $rest = $socialFeeds->unprotectedPostsAfter($search, $firstBatch[499]->entryId);

        self::assertCount(500, $firstBatch);
        self::assertCount(1, $rest);
    }

    private function post(Feed $feed, string $guid, ?string $contentHtml, ?string $authorUrl): Entry
    {
        $fetchedAt = new \DateTimeImmutable(self::FETCHED_AT);
        $entry = new Entry($feed, $guid, null, 'Title ' . $guid, $fetchedAt, $fetchedAt);
        $entry->recordText($entry->getText()->withContentHtml($contentHtml));
        $entry->setAuthor(new EntryAuthor('Someone', $authorUrl));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function socialFeed(SocialAccount $account, SocialFeedKind $kind, string $remoteId): SocialFeed
    {
        $feed = new Feed('social:test:' . ++$this->feedCount);
        $this->entityManager->persist($feed);
        $socialFeed = new SocialFeed($account, $feed, $kind, $remoteId);
        $this->entityManager->persist($socialFeed);
        $this->entityManager->flush();

        return $socialFeed;
    }

    private function subscribe(SocialFeed $socialFeed): Subscription
    {
        return $this->subscribeAs($this->user, $socialFeed);
    }

    private function subscribeAs(User $user, SocialFeed $socialFeed): Subscription
    {
        $subscribedAt = new \DateTimeImmutable('2026-10-12 10:00:00');
        $subscription = new Subscription($user, $socialFeed->getFeed(), $subscribedAt);
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    private function stranger(): User
    {
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        return (new UserFactory($this->entityManager, $hasher))->create('stranger@example.test');
    }

    private static function rusty(): PrivateFeedModel
    {
        return PrivateFeedModel::author(BlueskyProfiles::RUSTY, 'Rusty');
    }
}
