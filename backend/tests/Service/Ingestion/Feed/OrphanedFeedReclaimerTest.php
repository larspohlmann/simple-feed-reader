<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Feed;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\OrphanedFeedRepository;
use App\Repository\RowIds;
use App\Repository\ThreadChainRepository;
use App\Service\Ingestion\Feed\OrphanedFeedReclaimer;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\StoresThreads;

final class OrphanedFeedReclaimerTest extends DbTestCase
{
    use SeedsUsers;
    use StoresThreads;

    private const string NOW = '2026-07-01 10:00:00';

    private OrphanedFeedReclaimer $reclaimer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reclaimer = new OrphanedFeedReclaimer(new OrphanedFeedRepository(
            $this->entityManager,
            new ThreadChainRepository($this->entityManager, new RowIds($this->entityManager)),
        ));
    }

    public function testReclaimDeletesAFeedNobodySubscribesTo(): void
    {
        $feed = $this->feed('https://orphan.example.com/rss');

        self::assertTrue($this->reclaimer->reclaim($feed->requireId()));

        $this->entityManager->clear();
        self::assertNull($this->entityManager->getRepository(Feed::class)->find($feed->getId()));
    }

    public function testReclaimKeepsAFeedThatStillHasASubscriber(): void
    {
        $feed = $this->feed('https://kept.example.com/rss');
        $this->subscribe($this->user('keeper@example.com'), $feed);
        $feedId = $feed->requireId();

        self::assertFalse($this->reclaimer->reclaim($feedId));

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->getRepository(Feed::class)->find($feedId));
    }

    public function testReclaimTakesTheFeedsEntriesWithIt(): void
    {
        $feed = $this->feed('https://withentries.example.com/rss');
        $this->entityManager->persist(new Entry(
            $feed,
            'guid-1',
            'https://withentries.example.com/1',
            'Title',
            new \DateTimeImmutable(self::NOW),
            new \DateTimeImmutable(self::NOW),
        ));
        $this->entityManager->flush();

        $this->reclaimer->reclaim($feed->requireId());

        $this->entityManager->clear();
        self::assertSame(0, (int) $this->entityManager->createQuery(
            'SELECT COUNT(e.id) FROM App\Entity\Entry e',
        )->getSingleScalarResult());
    }

    public function testReclaimTakesATwentyDeepThreadWithIt(): void
    {
        $feed = $this->persistFeed('https://thread.example.com/rss');
        $this->persistThread($feed, 20);

        self::assertTrue($this->reclaimer->reclaim($feed->requireId()));

        $this->entityManager->clear();
        self::assertSame([], $this->entityManager->getRepository(Entry::class)->findAll());
    }

    public function testAFeedSubscribedBeforeTheReclaimKeepsItsThread(): void
    {
        $feed = $this->persistFeed('https://subscribed-thread.example.com/rss');
        [$root, $chain] = $this->persistThread($feed, 20);
        $this->subscribe($this->user('thread-reader@example.com'), $feed);
        $entryIds = array_map(static fn (Entry $entry): int => $entry->requireId(), [$root, ...$chain]);

        self::assertFalse($this->reclaimer->reclaim($feed->requireId()));

        $this->entityManager->clear();
        $entries = $this->entityManager->getRepository(Entry::class)->findBy(['id' => $entryIds]);
        self::assertCount(\count($entryIds), $entries);
    }

    public function testReclaimAllDeletesOnlyTheOrphans(): void
    {
        $orphanOne = $this->feed('https://orphan-1.example.com/rss');
        $orphanTwo = $this->feed('https://orphan-2.example.com/rss');
        $kept = $this->feed('https://kept-2.example.com/rss');
        $this->subscribe($this->user('keeper-2@example.com'), $kept);

        self::assertSame(2, $this->reclaimer->reclaimAll());

        $this->entityManager->clear();
        $feeds = $this->entityManager->getRepository(Feed::class);
        self::assertNull($feeds->find($orphanOne->getId()));
        self::assertNull($feeds->find($orphanTwo->getId()));
        self::assertNotNull($feeds->find($kept->getId()));
    }

    public function testReclaimAllOnACleanDatabaseDeletesNothing(): void
    {
        self::assertSame(0, $this->reclaimer->reclaimAll());
    }

    private function feed(string $url): Feed
    {
        $feed = new Feed($url);
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    private function subscribe(User $user, Feed $feed): void
    {
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable(self::NOW)));
        $this->entityManager->flush();
    }
}
