<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh\RefreshRunner;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Service\Ingestion\Refresh\Model\RefreshRequestModel;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunner;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Tests\DbTestCase;
use App\Tests\Support\RefreshRunners;
use App\Tests\Support\RejectedColumnValue;
use App\Tests\Support\ReloadsEntities;
use App\Tests\Support\StubFeedFetcher;
use App\Tests\Support\StubPassFetcher;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Clock\MockClock;

/** A feed whose entry the database rejects holds back no other feed (#2978). */
final class RefreshRunnerUnstorableFeedTest extends DbTestCase
{
    use ReloadsEntities;

    private const string UNSTORABLE = 'https://unstorable.example/feed.xml';
    private const string HEALTHY = 'https://healthy.example/feed.xml';

    private MockClock $clock;
    private StubPassFetcher $passes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-15 12:00:00', 'UTC');
        $this->passes = new StubPassFetcher($this->clock, concurrency: 1);
    }

    public function testTheNextRunPassesOverTheFeedAndStoresTheOthers(): void
    {
        $unstorable = $this->feedDue(self::UNSTORABLE, '-2 hours');
        $healthy = $this->feedDue(self::HEALTHY, '-1 hour');
        $this->entityManager->flush();
        $this->rejectEntriesOf(self::UNSTORABLE);

        $aborted = $this->runner()->run(RefreshRequestModel::allDue(60)->withoutPruning());
        $finished = $this->runner()->run(RefreshRequestModel::allDue(60)->withoutPruning());

        self::assertSame('aborted', $aborted->status);
        self::assertSame(1, $aborted->remaining);
        self::assertSame(1, $finished->fetched);
        self::assertSame(0, $finished->failed);
        self::assertSame(1, $this->countEntriesOf($healthy));
        self::assertSame(0, $this->countEntriesOf($unstorable));
        $postponed = $this->reload($unstorable);
        self::assertSame(1, $postponed->getConsecutiveFailures());
        self::assertGreaterThan($this->clock->now(), $postponed->getNextFetchAt());
    }

    private function runner(): RefreshRunner
    {
        return RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $this->clock)
            ->build($this->passes, new StubFeedFetcher());
    }

    private function feedDue(string $url, string $overdue): Feed
    {
        $feed = new Feed($url);
        $feed->scheduleNextFetchAt($this->clock->now()->modify($overdue));
        $this->entityManager->persist($feed);
        $this->passes->willReturn($url, FetchResponseModel::fetched($url, false, $this->rss($url), null, null));

        return $feed;
    }

    /** Thrown inside the commit, so Doctrine closes the manager as it does for a real rejected insert. */
    private function rejectEntriesOf(string $feedUrl): void
    {
        $this->entityManager->getEventManager()->addEventListener(
            Events::postPersist,
            new class ($feedUrl) {
                public function __construct(private readonly string $feedUrl)
                {
                }

                public function postPersist(PostPersistEventArgs $event): void
                {
                    $entity = $event->getObject();
                    if ($entity instanceof Entry && $entity->getFeed()->getUrl() === $this->feedUrl) {
                        throw RejectedColumnValue::exception();
                    }
                }
            },
        );
    }

    private function countEntriesOf(Feed $feed): int
    {
        return $this->entityManager->getRepository(Entry::class)->count(['feed' => $feed->requireId()]);
    }

    private function rss(string $url): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>T</title>'
            . '<item><title>One</title><link>' . $url . '/1</link><guid>' . $url . '-1</guid></item>'
            . '</channel></rss>';
    }
}
