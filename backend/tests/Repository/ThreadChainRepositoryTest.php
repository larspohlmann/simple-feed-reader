<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryMedium;
use App\Entity\EntryText;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Repository\LinkCardRepository;
use App\Repository\ThreadChainRepository;
use App\Service\Social\Social\Model\ThreadPostModel;
use App\Tests\DbTestCase;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\StoresThreads;
use App\Tests\Support\ThreadChains;

final class ThreadChainRepositoryTest extends DbTestCase
{
    use StoresThreads;

    public function testItListsTwentyLevelsDeepestFirst(): void
    {
        [$root, $chain] = $this->persistThread($this->persistFeed(), 20);

        $levels = $this->repository()->findDescendantLevelsDeepestFirst([$root->requireId()]);

        self::assertSame(
            array_map(static fn (int $continuationId): array => [$continuationId], array_reverse(self::idsOf($chain))),
            $levels,
        );
    }

    public function testABranchIsListedWithItsLevel(): void
    {
        $feed = $this->persistFeed();
        [$root, $chain] = $this->persistThread($feed, 2);
        $sibling = $this->persistEntry($feed, 'Thread sibling');
        $sibling->setParent($root);
        $this->entityManager->flush();

        $levels = $this->repository()->findDescendantLevelsDeepestFirst([$root->requireId()]);

        self::assertCount(2, $levels);
        self::assertSame([$chain[1]->requireId()], $levels[0]);
        self::assertEqualsCanonicalizing([$chain[0]->requireId(), $sibling->requireId()], $levels[1]);
    }

    public function testARootWithoutContinuationsHasNoDescendants(): void
    {
        $root = $this->persistEntry($this->persistFeed(), 'Lone post');

        self::assertSame([], $this->repository()->findDescendantLevelsDeepestFirst([$root->requireId()]));
        self::assertSame([], $this->repository()->findDescendantLevelsDeepestFirst([]));
    }

    public function testItListsGuidsByFeed(): void
    {
        $feed = $this->persistFeed();
        [, $chain] = $this->persistThread($feed, 2);

        $guidsByFeed = $this->repository()->findGuidsByFeed(self::idsOf($chain));

        self::assertSame([$feed->requireId()], array_keys($guidsByFeed));
        self::assertEqualsCanonicalizing(
            array_map(static fn (Entry $continuation): string => $continuation->getGuid(), $chain),
            $guidsByFeed[$feed->requireId()],
        );
        self::assertSame([], $this->repository()->findGuidsByFeed([]));
    }

    public function testItListsTheChainsUrlsDeepestFirstWithAMissingOneAsNull(): void
    {
        $root = $this->persistEntry($this->persistFeed(), 'Thread root');
        $first = $this->persistContinuation($root, 'https://m.example/@a/2', '2026-11-29 10:01:00');
        $second = $this->persistEntry($root->getFeed(), 'No address');
        $second->setParent($first);
        $this->entityManager->flush();
        $this->persistContinuation($second, 'https://m.example/@a/4', '2026-11-29 10:03:00');

        self::assertSame(
            ['https://m.example/@a/4', null, 'https://m.example/@a/2'],
            $this->repository()->findDescendantUrlsDeepestFirst($root),
        );
        $lone = $this->persistEntry($root->getFeed(), 'Lone');
        self::assertSame([], $this->repository()->findDescendantUrlsDeepestFirst($lone));
    }

    public function testAChainReadsOldestChildPerLevel(): void
    {
        $feed = $this->persistFeed();
        $root = $this->persistEntry($feed, 'Thread root');
        $newer = $this->persistContinuation($root, 'https://x.test/b1', '2026-11-29 11:00:00');
        $older = $this->persistContinuation($root, 'https://x.test/c1', '2026-11-29 10:30:00');
        $this->persistContinuation($older, 'https://x.test/c2', '2026-11-29 12:00:00');
        $this->persistContinuation($newer, 'https://x.test/b2', '2026-11-29 11:30:00');

        $chains = $this->repository()->findChainsByRootIds([$root->requireId()]);

        self::assertSame([$root->requireId()], array_keys($chains));
        self::assertSame(['https://x.test/c1', 'https://x.test/c2'], self::urlsOf($chains[$root->requireId()]));
    }

    public function testAnUndatedChildLosesToADatedOne(): void
    {
        $root = $this->persistEntry($this->persistFeed(), 'Thread root');
        $undated = $this->persistContinuation($root, 'https://x.test/undated', '2026-11-29 10:00:00');
        $undated->setPublishedAt(null);
        $this->entityManager->flush();
        $this->persistContinuation($root, 'https://x.test/dated', '2026-11-29 11:00:00');

        $chains = $this->repository()->findChainsByRootIds([$root->requireId()]);

        self::assertSame(['https://x.test/dated'], self::urlsOf($chains[$root->requireId()]));
    }

    public function testChildrenPublishedTogetherShowTheLowerId(): void
    {
        $root = $this->persistEntry($this->persistFeed(), 'Thread root');
        $this->persistContinuation($root, 'https://x.test/first', '2026-11-29 10:00:00');
        $this->persistContinuation($root, 'https://x.test/second', '2026-11-29 10:00:00');

        $chains = $this->repository()->findChainsByRootIds([$root->requireId()]);

        self::assertSame(['https://x.test/first'], self::urlsOf($chains[$root->requireId()]));
    }

    public function testTheChainStopsAtFourRows(): void
    {
        [$root] = $this->persistThread($this->persistFeed(), 6);

        $chains = $this->repository()->findChainsByRootIds([$root->requireId()]);

        self::assertCount(4, $chains[$root->requireId()]);
    }

    public function testEachRowCarriesItsOwnCard(): void
    {
        [$root, $chain] = $this->persistThread($this->persistFeed(), 2);
        $this->linkCards()->append(
            $chain[0],
            [SharedLinks::of($this->entityManager, new LinkCardContent('https://card.test/', 'C', null, null, 'S'))],
        );
        $this->entityManager->flush();

        $rows = $this->repository()->findChainsByRootIds([$root->requireId()])[$root->requireId()];

        self::assertSame('https://card.test/', $rows[0]->linkCard?->url);
        self::assertNull($rows[1]->linkCard);
    }

    public function testARowCarriesUrlDateHtmlAndMedia(): void
    {
        $root = $this->persistEntry($this->persistFeed(), 'Thread root');
        $continuation = $this->persistContinuation($root, 'https://x.test/c1', '2026-11-29 10:30:00');
        $continuation->recordText(new EntryText(null, '<p>Second</p>'));
        $continuation->setMedia([new EntryMedium('https://x.test/c1.jpg', 'image', 640, 480)], []);
        $this->entityManager->flush();

        $row = $this->repository()->findChainsByRootIds([$root->requireId()])[$root->requireId()][0];

        self::assertSame('https://x.test/c1', $row->url);
        self::assertEquals(new \DateTimeImmutable('2026-11-29 10:30:00'), $row->publishedAt);
        self::assertSame('<p>Second</p>', $row->html);
        self::assertEquals([new EntryMedium('https://x.test/c1.jpg', 'image', 640, 480)], $row->media);
        self::assertNull($row->linkCard);
    }

    public function testARootWithoutContinuationsHasNoChain(): void
    {
        $root = $this->persistEntry($this->persistFeed(), 'Lone post');

        self::assertSame([], $this->repository()->findChainsByRootIds([$root->requireId()]));
        self::assertSame([], $this->repository()->findChainsByRootIds([]));
    }

    public function testItFindsTheLowestIdPerUrlHashInTheFeed(): void
    {
        $feed = $this->persistFeed();
        $first = $this->persistUrlEntry($feed, 'https://x.test/a');
        $this->persistUrlEntry($feed, 'https://x.test/a');
        $other = $this->persistUrlEntry($feed, 'https://x.test/b');
        $this->persistUrlEntry($this->persistFeed('https://elsewhere.test/feed'), 'https://x.test/c');

        $found = $this->repository()->findInFeedByUrlHashes($feed, ['hash-a', 'hash-b', 'hash-c', 'hash-none']);

        self::assertSame(['hash-a' => $first, 'hash-b' => $other], $found);
        self::assertSame([], $this->repository()->findInFeedByUrlHashes($feed, []));
    }

    private function repository(): ThreadChainRepository
    {
        return ThreadChains::repository($this->entityManager);
    }

    private function linkCards(): LinkCardRepository
    {
        $repository = self::getContainer()->get(LinkCardRepository::class);
        self::assertInstanceOf(LinkCardRepository::class, $repository);

        return $repository;
    }

    private function persistContinuation(Entry $parent, string $url, string $publishedAt): Entry
    {
        $published = new \DateTimeImmutable($publishedAt);
        $continuation = new Entry($parent->getFeed(), $url, $url, $url, $published, $published);
        $continuation->setPublishedAt($published);
        $continuation->setParent($parent);
        $this->entityManager->persist($continuation);
        $this->entityManager->flush();

        return $continuation;
    }

    private function persistUrlEntry(Feed $feed, string $url): Entry
    {
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        $urlHash = 'hash-' . substr($url, -1);
        $entry = new Entry($feed, uniqid('guid-', true), $url, 'Linked', $published, $published, $urlHash);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /**
     * @param list<ThreadPostModel> $rows
     *
     * @return list<?string>
     */
    private static function urlsOf(array $rows): array
    {
        return array_map(static fn (ThreadPostModel $row): ?string => $row->url, $rows);
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private static function idsOf(array $entries): array
    {
        return array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
    }
}
