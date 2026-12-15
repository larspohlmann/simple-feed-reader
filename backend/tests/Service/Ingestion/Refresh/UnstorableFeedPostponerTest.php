<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh;

use App\Entity\Feed;
use App\Repository\FeedRepository;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Ingestion\Refresh\UnstorableFeedPostponer;
use App\Tests\DbTestCase;
use App\Tests\Support\FeedSchedulers;
use App\Tests\Support\ReloadsEntities;
use Symfony\Component\Clock\MockClock;

final class UnstorableFeedPostponerTest extends DbTestCase
{
    use ReloadsEntities;

    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-15 12:00:00', 'UTC');
    }

    public function testAFeedIsBackedOffThroughAClosedManager(): void
    {
        $feed = $this->storedFeed();
        $this->entityManager->close();

        $this->postponer()->postponeFeed($feed->requireId());

        $postponed = $this->reload($feed);
        self::assertSame(1, $postponed->getConsecutiveFailures());
        self::assertSame('The content of this feed could not be stored.', $postponed->getLastErrorMessage());
        self::assertGreaterThan($this->clock->now(), $postponed->getNextFetchAt());
    }

    public function testTheRefusedChangesOfAnOpenManagerAreDropped(): void
    {
        $feed = $this->storedFeed();
        $feed->recordCacheValidators('"refused"', null);
        $this->entityManager->persist(new Feed('https://refused.example/feed.xml'));

        $this->postponer()->postponeFeed($feed->requireId());

        self::assertNull($this->reload($feed)->getEtag());
        self::assertSame(0, $this->feeds()->count(['url' => 'https://refused.example/feed.xml']));
    }

    public function testEveryFurtherRefusalWaitsLonger(): void
    {
        $feed = $this->storedFeed();

        $this->postponer()->postponeFeed($feed->requireId());
        $first = $this->reload($feed)->getNextFetchAt();
        $this->postponer()->postponeFeed($feed->requireId());

        self::assertGreaterThan($first, $this->reload($feed)->getNextFetchAt());
    }

    public function testAFeedReclaimedMeanwhileIsLeftAlone(): void
    {
        $feed = $this->storedFeed();
        $feedId = $feed->requireId();
        $this->entityManager->remove($feed);
        $this->entityManager->flush();

        $this->postponer()->postponeFeed($feedId);

        self::assertNull($this->feeds()->find($feedId));
    }

    private function postponer(): UnstorableFeedPostponer
    {
        return new UnstorableFeedPostponer(
            new ManagerReopener($this->registry()),
            $this->entityManager,
            $this->feeds(),
            FeedSchedulers::build($this->clock),
        );
    }

    private function feeds(): FeedRepository
    {
        $feeds = $this->entityManager->getRepository(Feed::class);
        self::assertInstanceOf(FeedRepository::class, $feeds);

        return $feeds;
    }

    private function storedFeed(): Feed
    {
        $feed = new Feed('https://unstorable.example/feed.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }
}
