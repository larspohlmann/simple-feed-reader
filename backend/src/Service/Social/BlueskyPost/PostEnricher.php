<?php

declare(strict_types=1);

namespace App\Service\Social\BlueskyPost;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\ShareEnrichment;
use App\Enum\ShareEnrichmentKind;
use App\Enum\SourceFormat;
use App\Repository\ShareEnrichmentRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Ingestion\Ingest\RewrittenEntries;
use App\Service\Library\Search\EntryIndexer;
use App\Service\Outbound\Fetch\Exception\FetchException;
use App\Service\Social\BlueskyPost\EntryEmbedWriter\EntryEmbedWriterInterface;
use App\Service\Social\BlueskyPost\Exception\AppViewAnswerException;
use App\Service\Social\BlueskyPost\Model\FillOutcome;
use App\Service\Social\BlueskyPost\Support\BlueskyPostView;
use App\Service\Social\Thread\ThreadParents;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class PostEnricher
{
    private const int POSTS_PER_PASS = 100;

    private const int GIVEN_UP_PER_PASS = 200;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ShareEnrichmentRepository $enrichments,
        private AppViewClient $appView,
        private EntryEmbedWriterInterface $embedWriter,
        private RewrittenEntries $rewrittenEntries,
        private ThreadParents $threadParents,
        private NaiveUtcClock $clock,
        private LoggerInterface $logger,
        private EntryIndexer $entryIndexer,
    ) {
    }

    public function enrich(Feed $feed): void
    {
        $this->guarded(fn () => $this->enrichQueued($feed));
    }

    /** @param list<ShareEnrichment> $queued AppView rows, oldest first */
    public function complete(array $queued): void
    {
        $this->guarded(fn () => $this->claimAndSettle($queued, $this->clock->now()));
    }

    /**
     * A failure is logged, unless it closed the EntityManager: rethrown, so a refresh aborts under this feed.
     *
     * @param callable(): void $enrichment
     */
    private function guarded(callable $enrichment): void
    {
        try {
            $enrichment();
        } catch (\Exception $exception) {
            if (!$this->entityManager->isOpen()) {
                throw $exception;
            }
            $this->logger->error('Bluesky enrichment failed', ['exception' => $exception]);
        }
    }

    private function enrichQueued(Feed $feed): void
    {
        if (!$this->enrichments->hasPendingForFeed($feed, ShareEnrichmentKind::AppView)) {
            return;
        }
        $now = $this->clock->now();
        $this->drop(
            $this->enrichments->findClaimableGivenUpForFeed(
                $feed,
                ShareEnrichmentKind::AppView,
                $now,
                self::GIVEN_UP_PER_PASS,
            ),
            $now,
        );

        $this->claimAndSettle(
            $this->enrichments->findClaimableLiveForFeed(
                $feed,
                ShareEnrichmentKind::AppView,
                $now,
                self::POSTS_PER_PASS,
            ),
            $now,
        );
    }

    /** @param list<ShareEnrichment> $givenUp */
    private function drop(array $givenUp, \DateTimeImmutable $claimedAt): void
    {
        $claimed = $this->enrichments->claim($givenUp, $claimedAt);
        if ($claimed === []) {
            return;
        }
        foreach ($claimed as $row) {
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();
    }

    /**
     * A chunk settles only the rows the claim still holds: a slow pass may have outlived the lease on later ones. A row
     * handed to the link-card or self-thread pass is released only once its new kind is flushed, or an AppView pass
     * would refill it.
     *
     * @param list<ShareEnrichment> $queued
     */
    private function claimAndSettle(array $queued, \DateTimeImmutable $claimedAt): void
    {
        $claimed = $this->enrichments->claim($queued, $claimedAt);
        if ($claimed === []) {
            return;
        }

        $roots = self::collectRoots($claimed);
        $filled = [];
        $unsettled = [];
        foreach (array_chunk($claimed, AppViewClient::URIS_PER_CALL) as $chunk) {
            $held = $this->enrichments->stillHeld($chunk, $claimedAt);
            if ($held === []) {
                continue;
            }
            if ($this->appView->isThrottled()) {
                array_push($unsettled, ...$held);
                continue;
            }
            try {
                array_push($filled, ...$this->settle($held));
            } catch (FetchException | AppViewAnswerException $exception) {
                $this->logger->warning('Bluesky AppView gave no usable answer', ['exception' => $exception]);
                array_push($unsettled, ...$held);
            }
        }
        $this->entityManager->flush();
        $this->enrichments->release([...$unsettled, ...self::handedOn($claimed)], $claimedAt);
        $this->rewrittenEntries->settle($filled);
        $this->entryIndexer->forget(self::collectLinkedIds($roots));
    }

    /**
     * @param list<ShareEnrichment> $claimed
     *
     * @return list<Entry>
     */
    private static function collectRoots(array $claimed): array
    {
        $roots = [];
        foreach ($claimed as $row) {
            if ($row->getEntry()->getParent() === null) {
                $roots[] = $row->getEntry();
            }
        }

        return $roots;
    }

    /**
     * @param list<Entry> $roots the claimed entries that were roots before the pass
     *
     * @return list<int> those the pass linked under a parent
     */
    private static function collectLinkedIds(array $roots): array
    {
        $linkedIds = [];
        foreach ($roots as $entry) {
            if ($entry->getParent() !== null) {
                $linkedIds[] = $entry->requireId();
            }
        }

        return $linkedIds;
    }

    /**
     * @param list<ShareEnrichment> $claimed
     *
     * @return list<ShareEnrichment>
     */
    private static function handedOn(array $claimed): array
    {
        return array_values(array_filter(
            $claimed,
            static fn (ShareEnrichment $row): bool => $row->getKind() !== ShareEnrichmentKind::AppView,
        ));
    }

    /**
     * A post the AppView omits was deleted or hidden, so it is dequeued unfilled. One whose link still needs its card
     * stays queued for the link-card pass, and one with replies for the self-thread pass.
     *
     * @param list<ShareEnrichment> $chunk
     *
     * @return list<Entry> the entries it filled
     *
     * @throws FetchException|AppViewAnswerException when the AppView gave no usable answer
     */
    private function settle(array $chunk): array
    {
        $posts = $this->appView->posts(array_map(
            static fn (ShareEnrichment $pending): string => $pending->getEntry()->getGuid(),
            $chunk,
        ));

        $filled = [];
        foreach ($chunk as $pending) {
            $entry = $pending->getEntry();
            $post = $posts[$entry->getGuid()] ?? null;
            $outcome = $this->fillFrom($entry, $post);
            $this->linkToParentPost($entry, $post);
            if ($outcome !== FillOutcome::Unfilled && $entry->getParent() === null) {
                $filled[] = $entry;
            }
            $this->handOnOrDrop($pending, $post, $outcome);
        }

        return $filled;
    }

    private function fillFrom(Entry $entry, ?JsonNodeModel $post): FillOutcome
    {
        $outcome = $post === null ? FillOutcome::Unfilled : $this->filled($entry, $post);
        if ($outcome === FillOutcome::Unfilled) {
            $entry->setShareKind(null);
        }

        return $outcome;
    }

    /**
     * Called once the entry's share kind is settled, so a linked reply's card can raise its thread's root. A timeline
     * entry got its parent at ingest, and a repost there names the original's parent, never its own.
     */
    private function linkToParentPost(Entry $entry, ?JsonNodeModel $post): void
    {
        $parentUrl = $post === null ? null : BlueskyPostView::parseParentUrl($post);
        if ($parentUrl !== null && !SourceFormat::isSocial($entry->getFeed()->getSourceFormat())) {
            $this->threadParents->linkToParent($entry, $parentUrl);
        }
    }

    private function handOnOrDrop(ShareEnrichment $pending, ?JsonNodeModel $post, FillOutcome $outcome): void
    {
        if ($post !== null && BlueskyPostView::hasReplies($post)) {
            $pending->awaitSelfThread();

            return;
        }
        if ($outcome === FillOutcome::AwaitingLinkCards) {
            $pending->awaitLinkCards();

            return;
        }
        $this->entityManager->remove($pending);
    }

    private function filled(Entry $entry, JsonNodeModel $post): FillOutcome
    {
        try {
            return $this->embedWriter->fill($entry, $post);
        } catch (\Exception $exception) {
            $this->logger->warning(
                'Bluesky post {entry} could not be filled',
                ['entry' => $entry->requireId(), 'exception' => $exception],
            );

            return FillOutcome::Unfilled;
        }
    }
}
