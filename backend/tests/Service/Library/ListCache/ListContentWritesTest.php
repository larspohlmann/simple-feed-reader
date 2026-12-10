<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Entity\Category;
use App\Entity\DiscussionVote;
use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\EntryOrigin;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\PostCommunity;
use App\Entity\QuotedPostContent;
use App\Entity\SavedEntryOrigin;
use App\Entity\ShareEnrichment;
use App\Entity\SocialFeed;
use App\Entity\SocialLike;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Enum\ShareEnrichmentKind;
use App\Enum\SocialFeedKind;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Enum\VoteScore;
use App\Http\EntryListPageJson;
use App\Repository\EntryQuery;
use App\Repository\NetworkScope;
use App\Service\Library\ListCache\DeclaredWrites;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListContentWrites;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use PHPUnit\Framework\Attributes\DataProvider;

final class ListContentWritesTest extends DbTestCase
{
    use SeedsUsers;
    use SwitchesListCache;

    private const string PUBLISHED = '2026-11-14T09:00:00Z';

    private const string TABLE = '[`"]?\\w+[`"]?(?:\\s+(?:AS\\s+)?\\w+)?';

    /** A FROM or JOIN with every table it lists, comma joins included: `FROM a x, b y`. */
    private const string TABLE_LIST_PATTERN = '/\\b(?:FROM|JOIN)\\s+' . self::TABLE
        . '(?:\\s*,\\s*' . self::TABLE . ')*/i';

    private const string TABLE_PATTERN = '/(?:\\b(?:FROM|JOIN)\\s+|,\\s*)[`"]?(\\w+)/i';

    /** @return iterable<string, array{string, ListOrder}> */
    public static function cacheableShapes(): iterable
    {
        $shapes = [
            'all',
            'unread',
            'subscription',
            'tag',
            'group-tags',
            'group-feeds',
            'network-whole',
            'network-profiles',
            'network-searches',
        ];
        foreach ($shapes as $shape) {
            foreach (ListOrder::cases() as $order) {
                yield $shape . ' ' . $order->value => [$shape, $order];
            }
        }
    }

    #[DataProvider('cacheableShapes')]
    public function testWatchedTablesCoverEveryTableAPageReads(string $shape, ListOrder $order): void
    {
        $user = $this->user('pinned-tables@example.com');
        $subscription = $this->seedEveryEnrichment($user);
        $query = $this->buildShapeQuery($shape, $order, $user->requireId(), $subscription);
        $this->entityManager->clear();
        $recorder = $this->recorder();

        $page = $this->pages()->buildPage($query)->json;

        self::assertStringContainsString('"entries":[{', $page);
        $readTables = $this->collectReadTables($recorder->queries());
        self::assertContains('entry', $readTables);
        self::assertSame([], array_values(array_diff($readTables, ListContentWrites::WATCHED_TABLES)));
    }

    public function testTheUnscopedPageCarriesEveryEnrichment(): void
    {
        $user = $this->user('pinned-enrichments@example.com');
        $this->seedEveryEnrichment($user);
        $this->entityManager->clear();

        $page = $this->pages()->buildPage(new EntryQuery($user->requireId(), limit: EntryQuery::MAX_LIMIT))->json;

        self::assertStringContainsString('"duplicates":[{', $page);
        self::assertStringContainsString('"thread":[{', $page);
        self::assertStringContainsString('"linkCards":[{', $page);
        self::assertStringContainsString('"community":{', $page);
    }

    private function buildShapeQuery(
        string $shape,
        ListOrder $order,
        int $userId,
        Subscription $subscription,
    ): EntryQuery {
        $tag = $subscription->getTags()[0] ?? null;
        self::assertInstanceOf(Tag::class, $tag);

        return new EntryQuery(
            $userId,
            $shape === 'unread' ? EntryView::Unread : EntryView::All,
            subscriptionId: $shape === 'subscription' ? $subscription->requireId() : null,
            tagId: $shape === 'tag' ? $tag->requireId() : null,
            limit: EntryQuery::MAX_LIMIT,
            order: $order,
            networkScope: match ($shape) {
                'network-whole' => NetworkScope::whole(SocialNetwork::Mastodon),
                'network-profiles' => NetworkScope::profiles(SocialNetwork::Mastodon),
                'network-searches' => NetworkScope::searches(SocialNetwork::Mastodon),
                default => null,
            },
            feedGroup: match ($shape) {
                'group-tags' => FeedGroup::Tags,
                'group-feeds' => FeedGroup::Feeds,
                default => null,
            },
        );
    }

    public function testAWatchedWriteRaisesTheFlag(): void
    {
        $marks = $this->requireMarks();

        $this->contentWrites()->recordWrites(['messenger_messages', 'entry']);

        self::assertNotNull($marks->findUnseenContentToken());
    }

    public function testUnwatchedWriteRaisesNothing(): void
    {
        $marks = $this->requireMarks();

        $this->contentWrites()->recordWrites(['messenger_messages', 'worker_heartbeat']);

        self::assertNull($marks->findUnseenContentToken());
    }

    public function testACommittedWriteThroughTheAppConnectionRaisesTheFlag(): void
    {
        $marks = $this->requireMarks();
        $feed = new Feed('https://f.test/committed');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();
        $marks->recordContentSeen((string) $marks->findUnseenContentToken());
        self::assertNull($marks->findUnseenContentToken());

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE feed SET title = ? WHERE id = ?',
            ['Renamed', $feed->requireId()],
        );

        self::assertNotNull($marks->findUnseenContentToken());
    }

    public function testEveryWatchedTableIsSharedOrPerReaderNotBoth(): void
    {
        self::assertSame([], array_intersect(ListContentWrites::SHARED_TABLES, ListContentWrites::READER_TABLES));
        self::assertCount(22, array_unique(ListContentWrites::WATCHED_TABLES));
    }

    /** @return iterable<string, array{ListCacheWriteEffect}> */
    public static function effectsRecordedForTheCaller(): iterable
    {
        yield 'read state' => [ListCacheWriteEffect::ReadState];
        yield 'recorded by service' => [ListCacheWriteEffect::RecordedByService];
        yield 'reader wide' => [ListCacheWriteEffect::ReaderWide];
    }

    #[DataProvider('effectsRecordedForTheCaller')]
    public function testAReaderTableWrittenInsideADeclaredRequestLeavesTheTokenAlone(ListCacheWriteEffect $effect): void
    {
        $marks = $this->requireMarks();
        $this->declaredWrites()->recordDeclaredEffect($effect);

        $this->contentWrites()->recordWrites(['entry_label']);

        self::assertNull($marks->findUnseenContentToken());
        self::assertTrue($this->declaredWrites()->hasReaderTableWrite());
    }

    public function testARequestKilledBeforeItsResponseSetsTheTokenAtShutdown(): void
    {
        $marks = $this->requireMarks();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::ReadState);
        $this->contentWrites()->recordWrites(['entry_state']);

        $this->contentWrites()->settleUndecidedWrites();

        self::assertNotNull($marks->findUnseenContentToken());
    }

    public function testADecidedResponseLeavesTheTokenAloneAtShutdown(): void
    {
        $marks = $this->requireMarks();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::ReadState);
        $this->contentWrites()->recordWrites(['entry_state']);
        $this->declaredWrites()->forgetDeclaredEffect();

        $this->contentWrites()->settleUndecidedWrites();

        self::assertNull($marks->findUnseenContentToken());
    }

    public function testAReaderTableWrittenOutsideADeclaredRequestSetsTheToken(): void
    {
        $marks = $this->requireMarks();
        $user = $this->user('undeclared-reader-write@example.com');
        $entry = $this->subscribedEntry($user, 'https://f.test/undeclared', 'undeclared');
        $this->entityManager->persist(new EntryState($user, $entry));
        $this->entityManager->flush();
        $marks->recordContentSeen((string) $marks->findUnseenContentToken());

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry_state SET is_hidden = ? WHERE user_id = ?',
            [1, $user->requireId()],
        );

        self::assertNotNull($marks->findUnseenContentToken());
        self::assertFalse($this->declaredWrites()->hasReaderTableWrite());
    }

    public function testAReaderTableWrittenInsideARequestDeclaringNoEffectSetsTheToken(): void
    {
        $marks = $this->requireMarks();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::None);

        $this->contentWrites()->recordWrites(['subscription']);

        self::assertNotNull($marks->findUnseenContentToken());
        self::assertFalse($this->declaredWrites()->hasReaderTableWrite());
    }

    public function testAReaderTableWrittenInsideARefreshSetsTheToken(): void
    {
        $marks = $this->requireMarks();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::Refresh);

        $this->contentWrites()->recordWrites(['muted_entry']);

        self::assertNotNull($marks->findUnseenContentToken());
        self::assertFalse($this->declaredWrites()->hasReaderTableWrite());
    }

    public function testASharedTableWrittenInsideADeclaredRequestSetsTheToken(): void
    {
        $marks = $this->requireMarks();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::RecordedByService);

        $this->contentWrites()->recordWrites(['entry_state', 'entry']);

        self::assertNotNull($marks->findUnseenContentToken());
    }

    public function testACanonicalItemWriteInsideARecordedByServiceRequestLeavesTheTokenAlone(): void
    {
        $marks = $this->requireMarks();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::RecordedByService);

        $this->contentWrites()->recordWrites(['canonical_item', 'discussion_vote']);

        self::assertNull($marks->findUnseenContentToken());
    }

    public function testACanonicalItemWriteInsideAReaderWideRequestSetsTheToken(): void
    {
        $marks = $this->requireMarks();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::ReaderWide);

        $this->contentWrites()->recordWrites(['canonical_item']);

        self::assertNotNull($marks->findUnseenContentToken());
    }

    public function testACanonicalItemWriteInsideARefreshSetsTheToken(): void
    {
        $marks = $this->requireMarks();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::Refresh);

        $this->contentWrites()->recordWrites(['canonical_item']);

        self::assertNotNull($marks->findUnseenContentToken());
    }

    private function seedEveryEnrichment(User $user): Subscription
    {
        $feed = $this->subscribedFeed($user, 'https://f.test/root');
        $subscription = $this->entityManager->getRepository(Subscription::class)->findOneBy(['feed' => $feed]);
        self::assertInstanceOf(Subscription::class, $subscription);
        $tag = new Tag($user, 'pinned');
        $this->entityManager->persist($tag);
        $subscription->addTag($tag);
        $root = $this->entryIn($feed, 'root', 'url-hash-root');
        $this->category($root);
        $this->card($root, 'https://card.test/root');
        $root->shareQuotedPost(
            new QuotedPostContent('https://q.test/1', 'Q', 'q.test', null, null, 'quoted', [], null),
            SharedLinks::of($this->entityManager, new LinkCardContent('https://q.test/1', 'Q', null, null, 'Q')),
        );
        $root->selectDiscussionCounts()->recordSelfReplyCount(1);
        $this->entityManager->persist(
            new ShareEnrichment($root, ShareEnrichmentKind::LinkCards, new \DateTimeImmutable('2026-11-14')),
        );
        $child = $this->entryIn($feed, 'child', 'url-hash-child');
        $child->setParent($root);
        $this->card($child, 'https://card.test/child');
        $this->subscribedEntry($user, 'https://f.test/duplicate', 'duplicate', 'url-hash-root');
        $this->seedSocialPost($user);
        $this->seedLemmyCrossPosts($user);
        $this->seedSavedArticle($user);
        $this->entityManager->flush();

        return $subscription;
    }

    private function seedSocialPost(User $user): void
    {
        $account = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($user));
        $post = $this->subscribedEntry($user, 'https://mastodon.social/@Gargron.rss', 'mastodon-post');
        $this->entityManager->flush();
        CanonicalItems::linkAsIngested($this->entityManager, $post);
        $this->entityManager->flush();
        $item = $post->getCanonicalItem();
        self::assertNotNull($item);
        $published = new \DateTimeImmutable(self::PUBLISHED);
        $this->entityManager->persist(new SocialLike($user, $item, $account, '1', $published));
        $searchFeed = $this->subscribedFeed($user, sprintf('social:mastodon:%d:search:pinned', $account->requireId()));
        $searchFeed->setSourceFormat(SourceFormat::MASTODON_API);
        $this->entryIn($searchFeed, 'mastodon-search', null);
        $this->entityManager->persist(new SocialFeed($account, $searchFeed, SocialFeedKind::Search, 'pinned'));
    }

    private function seedLemmyCrossPosts(User $user): void
    {
        $account = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($user));
        foreach (['games', 'retrogaming'] as $community) {
            $feed = $this->subscribedFeed($user, 'https://lemmy.example/c/' . $community . '.xml');
            $page = 'https://lemmy.example/post/' . $community;
            $entry = LemmyPostEntries::buildEntry($feed, $page, publishedAt: self::PUBLISHED);
            $item = LemmyPostEntries::linkCrossPost($this->entityManager, $entry, $page, 'cross-post-hash');
            $this->entityManager->persist($entry);
            LemmyPostEntries::storeCommunity(
                $this->entityManager,
                $item,
                PostCommunity::fromIdentityAndUrl(
                    $community . '@lemmy.example',
                    'https://lemmy.example/c/' . $community,
                ),
            );
            $voted = new \DateTimeImmutable(self::PUBLISHED);
            $this->entityManager->persist(new DiscussionVote($user, $item, $account, VoteScore::Up, $voted));
        }
    }

    private function seedSavedArticle(User $user): void
    {
        $feed = $this->subscribedFeed($user, SavedFeedUrl::buildUrl($user->requireId(), null));
        $feed->setSourceFormat(SourceFormat::SAVED);
        $saved = $this->entryIn($feed, 'saved', null);
        $this->entityManager->persist(new SavedEntryOrigin($saved, new EntryOrigin('Heise', 'https://h.test/f.ico')));
    }

    private function subscribedEntry(User $user, string $feedUrl, string $guid, ?string $urlHash = null): Entry
    {
        return $this->entryIn($this->subscribedFeed($user, $feedUrl), $guid, $urlHash);
    }

    private function subscribedFeed(User $user, string $feedUrl): Feed
    {
        $feed = new Feed($feedUrl);
        $feed->setTitle('Seeded ' . $feedUrl);
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $this->entityManager->flush();

        return $feed;
    }

    private function entryIn(Feed $feed, string $guid, ?string $urlHash): Entry
    {
        $published = new \DateTimeImmutable(self::PUBLISHED);
        $entry = new Entry($feed, $guid, 'https://x.test/' . $guid, $guid, $published, $published, $urlHash);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function category(Entry $entry): void
    {
        $category = new Category('politics', '');
        $this->entityManager->persist($category);
        $this->entityManager->persist(new EntryCategory($entry, $category, 0, 'Politics'));
    }

    private function card(Entry $entry, string $url): void
    {
        $link = SharedLinks::of($this->entityManager, new LinkCardContent($url, 'T', null, null, 'S'));
        $this->entityManager->persist(new LinkCard($entry, 0, $link));
    }

    /**
     * @param list<string> $queries
     *
     * @return list<string>
     */
    private function collectReadTables(array $queries): array
    {
        $tables = [];
        foreach ($queries as $query) {
            preg_match_all(self::TABLE_LIST_PATTERN, $query, $matches);
            foreach ($matches[0] as $tableList) {
                preg_match_all(self::TABLE_PATTERN, $tableList, $named);
                array_push($tables, ...array_map(strtolower(...), $named[1]));
            }
        }

        return array_values(array_unique($tables));
    }

    private function requireMarks(): ListCacheMarks
    {
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $marks = self::getContainer()->get(ListCacheMarks::class);
        self::assertInstanceOf(ListCacheMarks::class, $marks);

        return $marks;
    }

    private function contentWrites(): ListContentWrites
    {
        $contentWrites = self::getContainer()->get(ListContentWrites::class);
        self::assertInstanceOf(ListContentWrites::class, $contentWrites);

        return $contentWrites;
    }

    private function declaredWrites(): DeclaredWrites
    {
        $declaredWrites = self::getContainer()->get(DeclaredWrites::class);
        self::assertInstanceOf(DeclaredWrites::class, $declaredWrites);

        return $declaredWrites;
    }

    private function pages(): EntryListPageJson
    {
        $pages = self::getContainer()->get(EntryListPageJson::class);
        self::assertInstanceOf(EntryListPageJson::class, $pages);

        return $pages;
    }

    private function recorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        return $recorder;
    }
}
