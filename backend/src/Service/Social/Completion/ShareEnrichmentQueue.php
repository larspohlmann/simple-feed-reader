<?php

declare(strict_types=1);

namespace App\Service\Social\Completion;

use App\Entity\Entry;
use App\Entity\QuotedPostContent;
use App\Entity\ShareEnrichment;
use App\Enum\ShareEnrichmentKind;
use App\Enum\ShareKind;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Social\Completion\Model\KnownSharesModel;
use App\Service\Social\Completion\Support\PostedLinkCard;
use App\Service\Social\Share\EntryShareClassifier;
use App\Service\Social\Share\PendingEmbed\PendingEmbedInterface;
use App\Service\Social\Share\PendingThread\PendingThreadInterface;
use App\Service\Social\Share\Support\ShareTargets;
use Doctrine\ORM\EntityManagerInterface;

/** Classifies each new entry and queues the ones whose embed or link cards are still to come. */
final readonly class ShareEnrichmentQueue
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private NaiveUtcClock $clock,
        private EntryShareClassifier $classifier,
        private PendingEmbedInterface $pendingEmbed,
        private PendingThreadInterface $pendingThread,
        private KnownShareSettler $knownShareSettler,
    ) {
    }

    /** @param list<Entry> $createdEntries persisted, not yet flushed: the caller flushes */
    public function queue(array $createdEntries): void
    {
        $this->queueWithKnownShares($createdEntries, KnownSharesModel::none());
    }

    /** @param list<Entry> $createdEntries persisted, not yet flushed: the caller flushes */
    public function queueWithKnownShares(array $createdEntries, KnownSharesModel $knownShares): void
    {
        $queuedAt = $this->clock->now();
        foreach ($createdEntries as $entry) {
            $this->queueOne($entry, $knownShares, $queuedAt);
        }
    }

    private function queueOne(Entry $entry, KnownSharesModel $knownShares, \DateTimeImmutable $queuedAt): void
    {
        $awaited = $this->settle($entry, $knownShares);
        $queued = self::awaitsOwnThread($entry, $knownShares) ? ShareEnrichmentKind::SelfThread : $awaited;
        if ($queued !== null) {
            $this->entityManager->persist(new ShareEnrichment($entry, $queued, $queuedAt));
        }
    }

    private static function awaitsOwnThread(Entry $entry, KnownSharesModel $knownShares): bool
    {
        return $entry->getParent() === null && $knownShares->hasRepliesFor($entry->getGuid());
    }

    /** @return ShareEnrichmentKind|null what the entry still waits for once its known shares are written */
    private function settle(Entry $entry, KnownSharesModel $knownShares): ?ShareEnrichmentKind
    {
        $post = $knownShares->findBlueskyPost($entry->getGuid());
        if ($post !== null) {
            return $this->knownShareSettler->settleEmbedded($entry, $post);
        }
        $this->classifier->classify($entry);
        $quote = self::findPostedQuote($entry, $knownShares);
        if ($quote !== null) {
            $this->knownShareSettler->settleQuoted($entry, $quote);

            return null;
        }

        return $this->settlePostedCard($entry, $knownShares);
    }

    private function settlePostedCard(Entry $entry, KnownSharesModel $knownShares): ?ShareEnrichmentKind
    {
        $posted = $entry->getShareKind() === ShareKind::Link ? $knownShares->findLinkCard($entry->getGuid()) : null;
        if ($posted === null) {
            return $this->detectAwaitedKind($entry);
        }
        $plan = ShareTargets::buildPlan($entry, []);
        if (PostedLinkCard::isSelfLinkCard($plan, $posted)) {
            $this->knownShareSettler->keepSelfLinkCard($posted);
        }
        $card = PostedLinkCard::resolveCard($plan, $posted);

        return $card === null
            ? $this->detectAwaitedKind($entry)
            : $this->knownShareSettler->settleCarded($entry, $card);
    }

    private static function findPostedQuote(Entry $entry, KnownSharesModel $knownShares): ?QuotedPostContent
    {
        return $entry->getShareKind() === ShareKind::Link ? $knownShares->findQuotedPost($entry->getGuid()) : null;
    }

    private function detectAwaitedKind(Entry $entry): ?ShareEnrichmentKind
    {
        if ($this->pendingEmbed->awaitsEmbed($entry)) {
            return ShareEnrichmentKind::AppView;
        }
        if ($this->pendingThread->awaitsThread($entry)) {
            return ShareEnrichmentKind::SelfThread;
        }

        return $entry->getShareKind() === ShareKind::Link ? ShareEnrichmentKind::LinkCards : null;
    }
}
