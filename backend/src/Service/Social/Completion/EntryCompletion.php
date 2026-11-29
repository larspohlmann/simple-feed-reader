<?php

declare(strict_types=1);

namespace App\Service\Social\Completion;

use App\Entity\Entry;
use App\Entity\ShareEnrichment;
use App\Enum\ShareEnrichmentKind;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\ShareEnrichmentRepository;
use App\Service\Content\LinkCard\Model\LinkCardBudgetModel;
use App\Service\Content\LinkCard\ShareLinkCards;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Social\BlueskyPost\PostEnricher;
use App\Service\Social\Completion\SelfThreadPass\SelfThreadPassInterface;

final readonly class EntryCompletion
{
    private const int LINK_CARD_FETCHES = 1;

    public function __construct(
        private EntryListRepository $entryList,
        private ShareEnrichmentRepository $enrichments,
        private PostEnricher $postEnricher,
        private SelfThreadPassInterface $selfThreads,
        private ShareLinkCards $shareLinkCards,
        private NaiveUtcClock $clock,
    ) {
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<EntryListRow> the caller's rows among them, as far as this call completed them
     */
    public function complete(int $userId, array $entryIds): array
    {
        $rows = $this->entryList->rowsByIdsIncludingMutedForUser($userId, $entryIds);
        $this->completeQueued(array_map(static fn (EntryListRow $row): Entry => $row->entry, $rows));

        return $rows;
    }

    /**
     * Bluesky posts go first, as one AppView call fills them all; self-reply threads follow, and link posts last, so a
     * root a fold hands on gets its cards in the same completion. Each step re-queries what the one before handed on.
     *
     * @param list<Entry> $entries
     */
    private function completeQueued(array $entries): void
    {
        $queued = $this->enrichments->findClaimableFor($entries, $this->clock->now());
        if ($queued === []) {
            return;
        }
        $this->postEnricher->complete(self::filterByKind($queued, ShareEnrichmentKind::AppView));
        $this->selfThreads->complete($this->loadClaimableByKind($entries, ShareEnrichmentKind::SelfThread));
        $this->shareLinkCards->complete(
            $this->loadClaimableByKind($entries, ShareEnrichmentKind::LinkCards),
            LinkCardBudgetModel::fetches(self::LINK_CARD_FETCHES),
        );
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<ShareEnrichment>
     */
    private function loadClaimableByKind(array $entries, ShareEnrichmentKind $kind): array
    {
        return self::filterByKind($this->enrichments->findClaimableFor($entries, $this->clock->now()), $kind);
    }

    /**
     * @param list<ShareEnrichment> $queued
     *
     * @return list<ShareEnrichment>
     */
    private static function filterByKind(array $queued, ShareEnrichmentKind $kind): array
    {
        return array_values(array_filter($queued, static fn (ShareEnrichment $row): bool => $row->getKind() === $kind));
    }
}
