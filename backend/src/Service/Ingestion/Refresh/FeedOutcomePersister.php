<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh;

use App\Entity\Feed;
use App\Repository\FeedRepository;
use App\Service\Ingestion\Feed\FeedScheduler;
use App\Service\Ingestion\Feed\Model\PublisherWaitModel;
use App\Service\Ingestion\Ingest\Pass\FeedIngestContext;
use App\Service\Ingestion\Parser\Exception\FeedParseException;
use App\Service\Ingestion\Refresh\Model\FeedOutcome;
use App\Service\Ingestion\Refresh\Model\FeedRefreshResultModel;
use App\Service\Ingestion\Refresh\Model\IncomingFeedModel;
use App\Service\Outbound\Fetch\Exception\FeedGoneException;
use App\Service\Outbound\Fetch\Exception\FeedThrottledException;
use App\Service\Outbound\Fetch\Exception\FetchException;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Service\Social\Social\Model\TimelinePageModel;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Psr\Log\LoggerInterface;

/** Stores one feed's fetch outcome and flushes it, so a budget exit never loses what an earlier feed committed. */
final readonly class FeedOutcomePersister
{
    private const int URL_MAX = 750;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private FeedRepository $feeds,
        private FeedBodyParser $bodyParser,
        private FeedScheduler $scheduler,
        private IncomingPageStore $pageStore,
        private FeedShareEnrichment $shareEnrichment,
        private UnstorableFeedPostponer $postponer,
        private LoggerInterface $logger,
    ) {
    }

    /** @throws \DateMalformedStringException */
    public function persist(Feed $feed, FetchOutcomeModel $outcome, \DateTimeImmutable $now): FeedRefreshResultModel
    {
        // Read before recordSuccess() stamps the new lastSuccessfulFetchAt (#384).
        $context = new FeedIngestContext($now, $feed->getLastSuccessfulFetchAt());

        return $this->guarded($feed, fn (): FeedRefreshResultModel => $this->record($feed, $outcome, $context));
    }

    /**
     * A social timeline's page: stored through the very step a fetched body takes, each reply linked to its parent.
     *
     * @throws \DateMalformedStringException
     */
    public function storeTimeline(Feed $feed, TimelinePageModel $page, \DateTimeImmutable $now): FeedRefreshResultModel
    {
        $context = new FeedIngestContext($now, $feed->getLastSuccessfulFetchAt());

        return $this->guarded(
            $feed,
            fn (): FeedRefreshResultModel => $this->pageStore->storeTimeline($feed, $page, $context),
        );
    }

    /** @throws \DateMalformedStringException */
    public function storeFailure(Feed $feed, \Exception $failure): FeedRefreshResultModel
    {
        return $this->guarded($feed, fn (): FeedRefreshResultModel => $this->recordFailure($feed, $failure));
    }

    /** @throws \DateMalformedStringException */
    public function storeThrottled(Feed $feed, ?int $retryAfterSeconds): FeedRefreshResultModel
    {
        return $this->guarded(
            $feed,
            fn (): FeedRefreshResultModel => $this->recordThrottled($feed, $retryAfterSeconds),
        );
    }

    /** @throws \DateMalformedStringException */
    public function storeHostWait(Feed $feed): FeedRefreshResultModel
    {
        return $this->guarded($feed, fn (): FeedRefreshResultModel => $this->recordHostWait($feed));
    }

    /**
     * @param \Closure(): FeedRefreshResultModel $store
     *
     * @throws \DateMalformedStringException
     */
    private function guarded(Feed $feed, \Closure $store): FeedRefreshResultModel
    {
        try {
            return $store();
        } catch (DriverException | ORMException $exception) {
            // A failed flush closes the EntityManager and detaches the pass's other feeds, so the run must stop here.
            $this->logger->error(
                'Refresh aborted: persistence failed for {url}',
                ['url' => $feed->getUrl(), 'exception' => $exception],
            );
            $this->postponer->postponeFeed($feed->requireId());

            return FeedRefreshResultModel::fromOutcome(FeedOutcome::Aborted);
        }
    }

    private function record(Feed $feed, FetchOutcomeModel $outcome, FeedIngestContext $context): FeedRefreshResultModel
    {
        try {
            $response = $outcome->responseOrThrow();
            if ($response->notModified) {
                return $this->storeNotModified($feed, $response);
            }

            $parsed = $this->bodyParser->parse($feed, $response->modifiedBody());
        } catch (FeedThrottledException $exception) {
            return $this->recordThrottled($feed, $exception->retryAfterSeconds, $exception->answeringUrl);
        } catch (FeedGoneException $exception) {
            return $this->recordGone($feed, $exception);
        } catch (FetchException | FeedParseException $exception) {
            return $this->recordFailure($feed, $exception);
        }
        $feed->recordCacheValidators($response->etag, $response->lastModified);
        $this->applyPermanentRedirect($feed, $response);

        // Outside the try: recording a failure flushes, which would bring a rolled-back page back.
        return $this->pageStore->store(
            $feed,
            IncomingFeedModel::parsed($parsed, $response->freshForSeconds),
            $context,
        );
    }

    /** @throws \DateMalformedStringException */
    private function storeNotModified(Feed $feed, FetchResponseModel $response): FeedRefreshResultModel
    {
        // A moved feed can answer 304 at its new address; without this the redirect chain is re-walked every time.
        $this->applyPermanentRedirect($feed, $response);
        $this->scheduler->recordNotModified($feed, new PublisherWaitModel($response->freshForSeconds));
        $this->entityManager->flush();
        $this->shareEnrichment->enrich($feed);

        return FeedRefreshResultModel::fromOutcome(FeedOutcome::NotModified);
    }

    /** @throws \DateMalformedStringException */
    private function recordThrottled(
        Feed $feed,
        ?int $retryAfterSeconds,
        ?string $answeringUrl = null,
    ): FeedRefreshResultModel {
        $this->scheduler->recordThrottled($feed, $retryAfterSeconds, $answeringUrl);
        $this->entityManager->flush();
        $this->logger->info('Feed rate limited: {url}', ['url' => $feed->getUrl()]);

        return FeedRefreshResultModel::fromOutcome(FeedOutcome::Throttled);
    }

    /** @throws \DateMalformedStringException */
    private function recordHostWait(Feed $feed): FeedRefreshResultModel
    {
        $this->scheduler->waitForHost($feed);
        $this->entityManager->flush();

        return FeedRefreshResultModel::fromOutcome(FeedOutcome::Throttled);
    }

    private function recordGone(Feed $feed, FeedGoneException $gone): FeedRefreshResultModel
    {
        $this->scheduler->recordGone($feed, $gone->getMessage());
        $this->entityManager->flush();
        $this->logger->warning('Feed gone: {url}', ['url' => $feed->getUrl(), 'exception' => $gone]);

        return FeedRefreshResultModel::fromOutcome(FeedOutcome::Failed);
    }

    /** @throws \DateMalformedStringException */
    private function recordFailure(Feed $feed, \Exception $failure): FeedRefreshResultModel
    {
        $this->scheduler->recordFailure($feed, $failure->getMessage());
        $this->entityManager->flush();
        $this->logger->warning('Feed refresh failed: {url}', ['url' => $feed->getUrl(), 'exception' => $failure]);

        return FeedRefreshResultModel::fromOutcome(FeedOutcome::Failed);
    }

    private function applyPermanentRedirect(Feed $feed, FetchResponseModel $response): void
    {
        if (!$response->permanentRedirect || $response->finalUrl === $feed->getUrl()) {
            return;
        }
        // A truncated URL is a broken URL, so an over-long target is declined rather than shortened.
        if (mb_strlen($response->finalUrl) > self::URL_MAX) {
            return;
        }
        // The url column is unique: a target another feed already claims leaves this feed where it is.
        if ($this->feeds->findOneBy(['url' => $response->finalUrl]) !== null) {
            return;
        }
        $feed->setUrl($response->finalUrl);
    }
}
