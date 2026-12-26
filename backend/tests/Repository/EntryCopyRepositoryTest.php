<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Repository\EntryCopyRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\LikedPostFixtures;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\PersistsEntryCopies;
use App\Tests\Support\SeedsUsers;

final class EntryCopyRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use PersistsEntryCopies;
    use SeedsUsers;

    private User $user;

    private Feed $feed;

    private Feed $otherFeed;

    private Feed $foreignFeed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->user('entry-copies@example.com');
        $this->feed = $this->persistFeed('https://copies.example/a.xml');
        $this->otherFeed = $this->persistFeed('https://copies.example/b.xml');
        $this->foreignFeed = $this->persistFeed('https://copies.example/foreign.xml');
        $this->subscribe($this->user, $this->feed);
        $this->subscribe($this->user, $this->otherFeed);
        $this->subscribe($this->user('entry-copies-other@example.com'), $this->foreignFeed);
    }

    public function testEntriesOfOneItemAreCopies(): void
    {
        $entry = $this->persistAt($this->feed, null);
        $copy = $this->persistAt($this->otherFeed, null);
        $this->linkToOneItem($entry, $copy);

        self::assertSame([$entry->requireId(), $copy->requireId()], $this->findCopyIds($entry));
    }

    public function testEntriesAtOneAddressAreCopiesWithAnItemOrWithout(): void
    {
        $entry = $this->persistAt($this->feed, 'https://article.example/1');
        $copy = $this->persistAt($this->otherFeed, 'https://article.example/1');
        $this->linkToOneItem($entry);

        self::assertSame([$entry->requireId(), $copy->requireId()], $this->findCopyIds($copy));
    }

    public function testACopyByItemAndByAddressIsListedOnce(): void
    {
        $entry = $this->persistAt($this->feed, 'https://article.example/1');
        $copy = $this->persistAt($this->otherFeed, 'https://article.example/1');
        $this->linkToOneItem($entry, $copy);

        self::assertSame([$entry->requireId(), $copy->requireId()], $this->findCopyIds($entry));
        self::assertSame([$entry->requireId(), $copy->requireId()], $this->findCopyIds($copy));
    }

    public function testACopyInAFeedTheUserDoesNotFollowIsLeftOut(): void
    {
        $entry = $this->persistAt($this->feed, 'https://article.example/1');
        $this->persistAt($this->foreignFeed, 'https://article.example/1');

        self::assertSame([$entry->requireId()], $this->findCopyIds($entry));
    }

    public function testEntriesWithoutItemAndAddressHaveOnlyThemselves(): void
    {
        $entry = $this->persistAt($this->feed, null);
        $other = $this->persistAt($this->otherFeed, null);

        self::assertSame([$entry->requireId()], $this->findCopyIds($entry));
        self::assertSame([$other->requireId()], $this->findCopyIds($other));
    }

    public function testACrossPostInAFollowedFeedIsACopy(): void
    {
        $entry = $this->persistAt($this->feed, 'https://lemmy.example/post/1');
        $crossPost = $this->persistAt($this->otherFeed, 'https://lemmy.example/post/2');
        $unrelated = $this->persistAt($this->otherFeed, 'https://lemmy.example/post/3');
        $this->linkToOwnItem($entry, 'shared');
        $this->linkToOwnItem($crossPost, 'shared');
        $this->linkToOwnItem($unrelated, 'another');

        self::assertSame([$entry->requireId(), $crossPost->requireId()], $this->findCopyIds($entry));
    }

    public function testACrossPostInAFeedTheUserDoesNotFollowIsLeftOut(): void
    {
        $entry = $this->persistAt($this->feed, 'https://lemmy.example/post/1');
        $this->linkToOwnItem($entry, 'shared');
        $this->linkToOwnItem($this->persistAt($this->foreignFeed, 'https://lemmy.example/post/2'), 'shared');

        self::assertSame([$entry->requireId()], $this->findCopyIds($entry));
    }

    public function testItemsWithoutACrossPostHashAreNoCopies(): void
    {
        $entry = $this->persistAt($this->feed, 'https://lemmy.example/post/1');
        $other = $this->persistAt($this->otherFeed, 'https://lemmy.example/post/2');
        $this->linkToOwnItem($entry, null);
        $this->linkToOwnItem($other, null);

        self::assertSame([$entry->requireId()], $this->findCopyIds($entry));
    }

    public function testCopyKeysOfEntriesInTwoFeedsWithOneUrlMatch(): void
    {
        [$entry, $copy] = $this->persistAddressCopies($this->user);

        $keys = $this->copies()->findCopyKeysByEntry([$entry->requireId(), $copy->requireId()]);

        $urlKey = 'url:' . hash('sha256', 'https://article.example/1');
        self::assertContains($urlKey, $keys[$entry->requireId()]);
        self::assertContains($urlKey, $keys[$copy->requireId()]);
    }

    public function testCopyKeysOfCrossPostsMatch(): void
    {
        [$post, $crossPost] = $this->persistCrossPosts($this->user);

        $keys = $this->copies()->findCopyKeysByEntry([$post->requireId(), $crossPost->requireId()]);

        $crossPostKey = 'crossPost:' . hash('sha256', 'labelled-cross-post');
        self::assertContains($crossPostKey, $keys[$post->requireId()]);
        self::assertContains($crossPostKey, $keys[$crossPost->requireId()]);
    }

    public function testCopiesOfOneItemShareItsCopyKey(): void
    {
        [$entry, $copy] = $this->persistItemCopies($this->user);

        $keys = $this->copies()->findCopyKeysByEntry([$entry->requireId(), $copy->requireId()]);

        $itemKey = 'item:' . $entry->getCanonicalItemId();
        self::assertContains($itemKey, $keys[$entry->requireId()]);
        self::assertContains($itemKey, $keys[$copy->requireId()]);
    }

    public function testAnEntryWithoutAUrlHasNoCopyKeyAndAGoneOneIsAbsent(): void
    {
        $plain = $this->persistAt($this->feed, null);

        self::assertSame(
            [$plain->requireId() => []],
            $this->copies()->findCopyKeysByEntry([$plain->requireId(), 999999]),
        );
    }

    public function testCopyKeysAreReadAcrossChunks(): void
    {
        $first = $this->persistAt($this->feed, 'https://article.example/1')->requireId();
        $second = $this->persistAt($this->otherFeed, 'https://article.example/2')->requireId();

        $keys = $this->copies()->findCopyKeysByEntry([$first, ...range(900000, 900600), $second]);

        self::assertSame(
            [
                $first => ['url:' . hash('sha256', 'https://article.example/1')],
                $second => ['url:' . hash('sha256', 'https://article.example/2')],
            ],
            $keys,
        );
    }

    public function testNoEntriesGiveNoCopyKeys(): void
    {
        self::assertSame([], $this->copies()->findCopyKeysByEntry([]));
    }

    /** @return list<int> */
    private function findCopyIds(Entry $entry): array
    {
        return $this->copies()->findCopyIds($this->user->requireId(), $entry->requireId());
    }

    private function copies(): EntryCopyRepository
    {
        $copies = self::getContainer()->get(EntryCopyRepository::class);
        self::assertInstanceOf(EntryCopyRepository::class, $copies);

        return $copies;
    }

    private function persistAt(Feed $feed, ?string $url): Entry
    {
        $published = new \DateTimeImmutable('2026-12-20 10:00:00');
        $urlHash = null === $url ? null : hash('sha256', $url);
        $entry = new Entry($feed, uniqid('guid-', true), $url, 'Copy', $published, $published, $urlHash);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function linkToOwnItem(Entry $entry, ?string $crossPostKey): void
    {
        $item = LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $entry,
            CanonicalItemKind::Lemmy,
            'lemmy:post-' . $entry->requireId(),
        );
        if (null !== $crossPostKey) {
            $item->recordCrossPostHash(hash('sha256', $crossPostKey));
        }
        $this->entityManager->flush();
    }

    private function linkToOneItem(Entry $entry, Entry ...$copies): void
    {
        $item = LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $entry,
            CanonicalItemKind::Mastodon,
            'mastodon:entry-copies',
        );
        foreach ($copies as $copy) {
            $copy->linkTo($item);
        }
        $this->entityManager->flush();
    }
}
