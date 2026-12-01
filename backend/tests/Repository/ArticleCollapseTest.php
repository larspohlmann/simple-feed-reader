<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Repository\CollapseScope;
use App\Repository\DuplicateCollapseDql;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\NetworkFeedSubscriptions;

final class ArticleCollapseTest extends DbTestCase
{
    private const string ARTICLE_URL = 'https://example.com/2026/a-story';

    private User $user;
    private Feed $outlet;
    private Feed $otherOutlet;
    private Feed $mastodon;
    private Feed $bluesky;
    private Feed $otherMastodon;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = new User('article-fold@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);
        $subscriptions = new NetworkFeedSubscriptions($this->entityManager);
        $this->outlet = $subscriptions->subscribe($this->user, NetworkFeedSubscriptions::PLAIN)->getFeed();
        $this->otherOutlet = $subscriptions->subscribe($this->user, 'https://other.example/feed.xml')->getFeed();
        $this->mastodon = $subscriptions->subscribe($this->user, NetworkFeedSubscriptions::MASTODON_PROFILE)->getFeed();
        $this->bluesky = $subscriptions->subscribe($this->user, NetworkFeedSubscriptions::BLUESKY_PROFILE)->getFeed();
        $this->otherMastodon = $subscriptions->subscribe($this->user, 'https://mastodon.social/@alice.rss')->getFeed();
    }

    public function testAnArticleHidesThePostsThatShareItWhateverTheIds(): void
    {
        $article = $this->persistTheArticleBetweenTwoPosts();

        self::assertSame([$article->getId()], $this->listIds($this->foldingScope()));
    }

    public function testWithoutAnOutletEveryPostSurvives(): void
    {
        $later = $this->persistPost($this->mastodon, '2026-11-14T10:05:00Z', 'shared-article');
        $earlier = $this->persistPost($this->bluesky, '2026-11-14T10:00:00Z', 'shared-article');
        $this->entityManager->flush();

        self::assertSame([$later->getId(), $earlier->getId()], $this->listIds($this->foldingScope()));
    }

    public function testAStrangersPostStaysWhenAKeyedCrossPostFoldsUnderAnUnkeyedOne(): void
    {
        $unkeyedOriginal = $this->persistPost($this->bluesky, '2026-11-14T09:59:00Z', null);
        $keyedCrossPost = $this->persistPost($this->mastodon, '2026-11-14T10:00:00Z', 'shared-article');
        $this->linkCrossPost($unkeyedOriginal, CanonicalItemKind::Bluesky);
        $this->linkCrossPost($keyedCrossPost, CanonicalItemKind::Mastodon);
        $strangersPost = $this->persistPost($this->otherMastodon, '2026-11-14T10:05:00Z', 'shared-article');
        $this->entityManager->flush();

        self::assertSame(
            [$unkeyedOriginal->getId(), $strangersPost->getId()],
            $this->listIds($this->foldingScope()),
        );
    }

    public function testAStrangersPostStaysWhenAKeyedItemCopyFoldsUnderAnUnkeyedOne(): void
    {
        $unkeyedCopy = $this->persistPost($this->mastodon, '2026-11-14T10:00:00Z', null);
        $keyedCopy = $this->persistPost($this->otherMastodon, '2026-11-14T10:00:00Z', 'shared-article');
        $item = CanonicalItems::buildItem(CanonicalItemKind::Mastodon, 'mastodon:one-post');
        $this->entityManager->persist($item);
        $unkeyedCopy->linkTo($item);
        $keyedCopy->linkTo($item);
        $strangersPost = $this->persistPost($this->bluesky, '2026-11-14T10:05:00Z', 'shared-article');
        $this->entityManager->flush();

        self::assertSame(
            [$unkeyedCopy->getId(), $strangersPost->getId()],
            $this->listIds($this->foldingScope()),
        );
    }

    public function testCrossPostsSharingAnArticleNeverBothDisappear(): void
    {
        $later = $this->persistPost($this->mastodon, '2026-11-14T10:05:00Z', 'shared-article');
        $earlier = $this->persistPost($this->bluesky, '2026-11-14T10:00:00Z', 'shared-article');
        $this->linkCrossPost($later, CanonicalItemKind::Mastodon);
        $this->linkCrossPost($earlier, CanonicalItemKind::Bluesky);
        $this->entityManager->flush();

        self::assertSame([$earlier->getId()], $this->listIds($this->foldingScope()));
    }

    public function testTwoOutletCopiesKeepTheLowestIdAsTheUrlFoldDoes(): void
    {
        $lower = $this->persistArticle($this->outlet, '2026-11-14T10:05:00Z');
        $this->persistArticle($this->otherOutlet, '2026-11-14T10:00:00Z');
        $this->entityManager->flush();

        self::assertSame([$lower->getId()], $this->listIds($this->foldingScope()));
    }

    public function testAPostWithoutAKeyNeverFolds(): void
    {
        $post = $this->persistPost($this->mastodon, '2026-11-14T10:00:00Z', null);
        $article = $this->persistArticle($this->outlet, '2026-11-14T10:05:00Z');
        $this->entityManager->flush();

        self::assertSame([$post->getId(), $article->getId()], $this->listIds($this->foldingScope()));
    }

    public function testTheFoldIsOffUnlessTheScopeOptsIn(): void
    {
        $this->persistTheArticleBetweenTwoPosts();

        self::assertCount(3, $this->listIds(CollapseScope::fromScope(self::applyNoScope(...))));
    }

    private function persistTheArticleBetweenTwoPosts(): Entry
    {
        $articleHash = hash('sha256', self::ARTICLE_URL);
        $this->persistPost($this->mastodon, '2026-11-14T10:00:00Z', $articleHash);
        $article = $this->persistArticle($this->outlet, '2026-11-14T11:00:00Z');
        $this->persistPost($this->bluesky, '2026-11-14T09:00:00Z', $articleHash);
        $this->entityManager->flush();

        return $article;
    }

    private function persistArticle(Feed $outlet, string $publishedAt): Entry
    {
        $entry = $this->persistEntry(
            new Entry(
                $outlet,
                'article-' . $publishedAt,
                self::ARTICLE_URL,
                'Article',
                new \DateTimeImmutable($publishedAt),
                new \DateTimeImmutable($publishedAt),
                hash('sha256', self::ARTICLE_URL),
            ),
            $publishedAt,
        );
        self::assertSame(hash('sha256', self::ARTICLE_URL), $entry->getLocation()->getArticleHash());

        return $entry;
    }

    private function persistPost(Feed $feed, string $publishedAt, ?string $articleHash): Entry
    {
        $post = new Entry(
            $feed,
            'post-' . $publishedAt,
            null,
            'Post',
            new \DateTimeImmutable($publishedAt),
            new \DateTimeImmutable($publishedAt),
        );
        if ($articleHash !== null) {
            $post->getLocation()->setArticleHash($articleHash);
        }

        return $this->persistEntry($post, $publishedAt);
    }

    private function persistEntry(Entry $entry, string $publishedAt): Entry
    {
        $entry->setPublishedAt(new \DateTimeImmutable($publishedAt));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function linkCrossPost(Entry $post, CanonicalItemKind $kind): void
    {
        $item = CanonicalItems::buildItem($kind, $kind->value . ':' . $post->requireId());
        $item->recordCrossPostHash('cross-post');
        $this->entityManager->persist($item);
        $post->linkTo($item);
    }

    private function foldingScope(): CollapseScope
    {
        return CollapseScope::fromScope(self::applyNoScope(...))->withArticleFold();
    }

    private static function applyNoScope(): void
    {
    }

    /**
     * @return list<int>
     */
    private function listIds(CollapseScope $scope): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('e.id')
            ->from(Entry::class, 'e')
            ->join(Subscription::class, 's', 'ON', 's.feed = e.feed AND s.user = :user')
            ->orderBy('e.id', 'ASC');
        $this->collapse()->apply($qb, $scope, $this->user->requireId());

        /** @var list<int|string> $ids */
        $ids = $qb->getQuery()->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    private function collapse(): DuplicateCollapseDql
    {
        $collapse = self::getContainer()->get(DuplicateCollapseDql::class);
        self::assertInstanceOf(DuplicateCollapseDql::class, $collapse);

        return $collapse;
    }
}
