<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Entity\Category;
use App\Entity\DiscussionVote;
use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\EntryOrigin;
use App\Entity\Feed;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\PostCommunity;
use App\Entity\QuotedPostContent;
use App\Entity\SavedEntryOrigin;
use App\Entity\ShareEnrichment;
use App\Entity\SocialLike;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\ShareEnrichmentKind;
use App\Enum\SourceFormat;
use App\Enum\VoteScore;
use App\Http\EntryListPageJson;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListContentWrites;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;

final class ListContentWritesTest extends DbTestCase
{
    use SeedsUsers;

    private const string PUBLISHED = '2026-11-14T09:00:00Z';

    public function testWatchedTablesCoverEveryTableAPageReads(): void
    {
        $user = $this->user('pinned-tables@example.com');
        $this->seedEveryEnrichment($user);
        $this->entityManager->clear();
        $recorder = $this->recorder();

        $page = $this->pages()->buildPageJson(new EntryQuery($user->requireId(), limit: EntryQuery::MAX_LIMIT));

        self::assertStringContainsString('"duplicates":[{', $page);
        self::assertStringContainsString('"thread":[{', $page);
        $readTables = $this->collectReadTables($recorder->queries());
        self::assertContains('link_card', $readTables);
        self::assertSame([], array_values(array_diff($readTables, ListContentWrites::WATCHED_TABLES)));
    }

    public function testAWatchedWriteRaisesTheFlag(): void
    {
        $marks = $this->requireMarks();

        $this->contentWrites()->recordWrites(['messenger_messages', 'entry']);

        self::assertTrue($marks->takeContentChanged());
    }

    public function testUnwatchedWriteRaisesNothing(): void
    {
        $marks = $this->requireMarks();

        $this->contentWrites()->recordWrites(['messenger_messages', 'worker_heartbeat']);

        self::assertFalse($marks->takeContentChanged());
    }

    public function testACommittedWriteThroughTheAppConnectionRaisesTheFlag(): void
    {
        $marks = $this->requireMarks();
        $feed = new Feed('https://f.test/committed');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();
        $marks->takeContentChanged();

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE feed SET title = ? WHERE id = ?',
            ['Renamed', $feed->requireId()],
        );

        self::assertTrue($marks->takeContentChanged());
    }

    private function seedEveryEnrichment(User $user): void
    {
        $feed = $this->subscribedFeed($user, 'https://f.test/root');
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
            preg_match_all('/\b(?:FROM|JOIN)\s+[`"]?(\w+)/i', $query, $matches);
            array_push($tables, ...array_map(strtolower(...), $matches[1]));
        }

        return array_values(array_unique($tables));
    }

    private function requireMarks(): ListCacheMarks
    {
        $connection = self::getContainer()->get(ListCacheConnection::class);
        self::assertInstanceOf(ListCacheConnection::class, $connection);
        if (!$connection->isAvailable()) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the list cache runs against Docker.');
        }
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
