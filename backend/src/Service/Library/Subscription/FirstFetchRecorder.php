<?php

declare(strict_types=1);

namespace App\Service\Library\Subscription;

use App\Entity\Subscription;
use App\Repository\UnreadCountRepository;
use App\Service\Ingestion\Feed\FeedScheduler;
use App\Service\Ingestion\Feed\Model\PublisherWaitModel;
use App\Service\Ingestion\Ingest\ArrivedEntries;
use App\Service\Ingestion\Ingest\EntryIngestor;
use App\Service\Ingestion\Ingest\Pass\FeedIngestContext;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedFeedModel;
use App\Service\Social\Completion\ShareEnrichmentQueue;
use App\Service\Sourcing\Discovery\Model\DiscoveredFeedModel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Stores the document discovery already read as a feed's first fetch: entries, caching validators and schedule.
 * Fetching it again seconds later is what rationing sites answer with 429 (FeedThrottledException); the favicon
 * waits for the next sweep, so the host is not asked again at once.
 */
final readonly class FirstFetchRecorder
{
    /**
     * Bounds the subscribe request, not retention: a whole-archive feed (841 items in #384) would make it crawl.
     * A dated entry that is cut arrives on the next refresh with the same effective date.
     */
    private const int FIRST_FETCH_MAX_ENTRIES = 200;

    public function __construct(
        private EntryIngestor $ingestor,
        private FeedScheduler $scheduler,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private ShareEnrichmentQueue $enrichmentQueue,
        private ArrivedEntries $arrived,
        private UnreadCountRepository $unreadCounts,
    ) {
    }

    /**
     * A feed somebody already fetched is left alone: its schedule and history are its own.
     *
     * @return int the subscription's unread count, or 0 for a feed left alone
     *
     * @throws \DateMalformedStringException
     */
    public function record(Subscription $subscription, DiscoveredFeedModel $discovered): int
    {
        $feed = $subscription->getFeed();
        if (null !== $feed->getLastFetchedAt()) {
            return 0;
        }

        $createdEntries = $this->ingestor->ingest(
            $feed,
            $this->newest($discovered->document),
            new FeedIngestContext($this->clock->now(), null),
        );
        $feed->recordCacheValidators($discovered->etag, $discovered->lastModified);
        $this->scheduler->recordSuccess(
            $feed,
            \count($createdEntries),
            new PublisherWaitModel(ttlMinutes: $discovered->document->ttlMinutes ?? 0),
        );
        $this->enrichmentQueue->queue($createdEntries);
        $this->entityManager->flush();

        $this->arrived->settle($createdEntries);

        return $this->unreadCounts->countForSubscription(
            $subscription->getUser()->requireId(),
            $subscription->requireId(),
        );
    }

    /**
     * The newest FIRST_FETCH_MAX_ENTRIES entries, newest publication first and a null date last; usort is stable, so
     * ties keep the feed's order.
     */
    private function newest(ParsedFeedModel $document): ParsedFeedModel
    {
        $entries = $document->entries;
        usort($entries, self::byPublicationDateDescending(...));
        $newest = array_slice($entries, 0, self::FIRST_FETCH_MAX_ENTRIES);

        return $document->withEntries($newest);
    }

    private static function byPublicationDateDescending(ParsedEntryModel $left, ParsedEntryModel $right): int
    {
        if ($left->publishedAt === null) {
            return $right->publishedAt === null ? 0 : 1;
        }
        if ($right->publishedAt === null) {
            return -1;
        }

        return $right->publishedAt <=> $left->publishedAt;
    }
}
