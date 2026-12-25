<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh;

use App\Entity\Feed;
use App\Repository\FeedRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Ingestion\Refresh\DueFeedBacklog;
use App\Service\Operations\Queue\Model\QueueName;
use App\Tests\DbTestCase;
use Symfony\Component\Clock\MockClock;

final class DueFeedBacklogTest extends DbTestCase
{
    public function testCountsTheFeedsDueNowAndDatesTheMostOverdue(): void
    {
        $this->persistFeed('https://overdue.test/feed', '2026-07-21 09:00:00');
        $this->persistFeed('https://due.test/feed', '2026-07-21 11:00:00');
        $this->persistFeed('https://later.test/feed', '2026-07-21 13:00:00');
        $this->entityManager->flush();

        $backlog = $this->source()->findBacklog(QueueName::DueFeeds);

        self::assertSame(2, $backlog->waiting);
        self::assertSame('2026-07-21 09:00:00', $backlog->oldestQueuedAt?->format('Y-m-d H:i:s'));
    }

    private function persistFeed(string $url, string $nextFetchAt): void
    {
        $feed = new Feed($url);
        $feed->scheduleNextFetchAt(new \DateTimeImmutable($nextFetchAt));
        $this->entityManager->persist($feed);
    }

    private function source(): DueFeedBacklog
    {
        $feeds = self::getContainer()->get(FeedRepository::class);
        self::assertInstanceOf(FeedRepository::class, $feeds);

        return new DueFeedBacklog($feeds, new NaiveUtcClock(new MockClock('2026-07-21 12:00:00', 'UTC')));
    }
}
