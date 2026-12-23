<?php

declare(strict_types=1);

namespace App\Service\Library\EntryList;

use App\Entity\Entry;
use App\Enum\CommentsLoad;
use App\Enum\SourceFormat;
use App\Repository\EntryCategoryRepository;
use App\Repository\EntryLabelRepository;
use App\Repository\EntryListRow;
use App\Repository\EntryListRowDiscussion;
use App\Repository\EntryListRowEnrichment;
use App\Repository\EntryListRowGroupings;
use App\Repository\EntryListRowSocial;
use App\Repository\LinkCardRepository;
use App\Repository\SavedEntryOriginRepository;
use App\Repository\SavedSearchEntryRepository;
use App\Repository\ShareEnrichmentRepository;
use App\Repository\ThreadChainRepository;
use App\Service\Content\Comments\Support\SubstackPostAddress;

/**
 * Gives a page of rows their categories, saved searches, labels, Trending story, link cards, thread posts, pending
 * flag, social state, discussion and saved origin: one query per lookup, one per thread level, one for the thread
 * posts' cards and one for the stories' sizes.
 */
final readonly class EntryListRowEnricher
{
    public function __construct(
        private EntryCategoryRepository $categories,
        private SavedSearchEntryRepository $memberships,
        private LinkCardRepository $linkCards,
        private ShareEnrichmentRepository $shareEnrichments,
        private ThreadChainRepository $threadChains,
        private SavedEntryOriginRepository $savedOrigins,
        private ConnectedAccountStates $connectedAccountStates,
        private EntryLabelRepository $entryLabels,
        private EntryStories $entryStories,
    ) {
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return list<EntryListRow>
     */
    public function enrich(array $rows, int $userId): array
    {
        $entries = self::entriesById($rows);
        $groupings = $this->collectGroupings($userId, array_keys($entries));

        return self::applyEnrichments($rows, $this->enrichmentsByEntryId($rows, $entries, $userId, $groupings));
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return list<EntryListRow>
     */
    public function enrichContent(array $rows, int $userId): array
    {
        return self::applyEnrichments($rows, $this->enrichmentsByEntryId($rows, self::entriesById($rows), $userId, []));
    }

    /**
     * Only what the per-user state carries: saved searches, labels, the Trending story and the social like and vote.
     *
     * @param list<EntryListRow> $rows
     *
     * @return list<EntryListRow>
     */
    public function enrichState(array $rows, int $userId): array
    {
        $entries = self::entriesById($rows);
        $groupings = $this->collectGroupings($userId, array_keys($entries));
        $states = $this->connectedAccountStates->buildStates($entries, $userId);

        $enrichments = [];
        foreach (array_keys($entries) as $entryId) {
            $enrichments[$entryId] = new EntryListRowEnrichment(
                groupings: $groupings[$entryId] ?? new EntryListRowGroupings(),
                social: $states->social[$entryId] ?? null,
                lemmy: $states->lemmy[$entryId] ?? null,
            );
        }

        return self::applyEnrichments($rows, $enrichments);
    }

    /**
     * @param list<EntryListRow> $rows
     * @param array<int, EntryListRowEnrichment> $enrichments
     *
     * @return list<EntryListRow>
     */
    private static function applyEnrichments(array $rows, array $enrichments): array
    {
        return array_map(static fn (EntryListRow $row): EntryListRow => $row->enrichedFrom($enrichments), $rows);
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, EntryListRowGroupings>
     */
    private function collectGroupings(int $userId, array $entryIds): array
    {
        $savedSearches = $this->memberships->savedSearchesByEntry($userId, $entryIds);
        $labels = $this->entryLabels->findLabelsByEntryIds($userId, $entryIds);
        $stories = $this->entryStories->findByEntry($userId, $entryIds);

        $groupings = [];
        foreach ($entryIds as $entryId) {
            $groupings[$entryId] = new EntryListRowGroupings(
                $savedSearches[$entryId] ?? [],
                $labels[$entryId] ?? [],
                $stories[$entryId] ?? null,
            );
        }

        return $groupings;
    }

    /**
     * @param list<EntryListRow> $rows
     * @param array<int, Entry> $entries
     * @param array<int, EntryListRowGroupings> $groupings
     *
     * @return array<int, EntryListRowEnrichment>
     */
    private function enrichmentsByEntryId(array $rows, array $entries, int $userId, array $groupings): array
    {
        $entryIds = array_keys($entries);
        $categories = $this->categories->labelsByEntryIds($entryIds);
        $linkCards = $this->linkCards->contentsByEntryIds($entryIds);
        $threads = $this->threadChains->findChainsByRootIds(self::collectSelfRepliedIds($entries));
        $pendingIds = array_flip($this->shareEnrichments->findPendingEntryIds(self::collectTopLevelEntryIds($rows)));
        $states = $this->connectedAccountStates->buildStates($entries, $userId);
        $origins = $this->savedOrigins->originsByEntryIds(self::collectSavedEntryIds($entries));

        $enrichments = [];
        foreach ($entryIds as $entryId) {
            $enrichments[$entryId] = new EntryListRowEnrichment(
                categories: $categories[$entryId] ?? [],
                groupings: $groupings[$entryId] ?? new EntryListRowGroupings(),
                linkCards: $linkCards[$entryId] ?? [],
                pending: isset($pendingIds[$entryId]),
                social: $states->social[$entryId] ?? null,
                discussion: self::buildDiscussionRow($entries[$entryId], $states->social[$entryId] ?? null),
                origin: $origins[$entryId] ?? null,
                threadPosts: $threads[$entryId] ?? [],
                lemmy: $states->lemmy[$entryId] ?? null,
            );
        }

        return $enrichments;
    }

    /**
     * @param array<int, Entry> $entries
     *
     * @return list<int>
     */
    private static function collectSavedEntryIds(array $entries): array
    {
        return array_keys(array_filter(
            $entries,
            static fn (Entry $entry): bool => SourceFormat::isSaved($entry->getFeed()->getSourceFormat()),
        ));
    }

    /**
     * @param array<int, Entry> $entries
     *
     * @return list<int> the entries counting replies by their author: only those continue in a chain
     */
    private static function collectSelfRepliedIds(array $entries): array
    {
        return array_keys(array_filter(
            $entries,
            static fn (Entry $entry): bool => $entry->selectDiscussionCounts()->getSelfReplyCount() > 0,
        ));
    }

    private static function buildDiscussionRow(Entry $entry, ?EntryListRowSocial $social): ?EntryListRowDiscussion
    {
        $isPlatformThread = null !== $social || null !== SubstackPostAddress::findPost($entry);

        return $isPlatformThread ? new EntryListRowDiscussion($entry->getUrl(), CommentsLoad::Auto) : null;
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return array<int, Entry> the entries of these rows, their duplicates and their folded shares, each once, by id
     */
    private static function entriesById(array $rows): array
    {
        $entries = [];
        foreach ($rows as $row) {
            foreach ([$row, ...$row->duplicates, ...$row->foldedShares] as $member) {
                $entries[$member->entry->requireId()] = $member->entry;
            }
        }

        return $entries;
    }

    /**
     * Only a top-level row can be pending, never one of its duplicates or folded shares.
     *
     * @param list<EntryListRow> $rows
     *
     * @return list<int>
     */
    private static function collectTopLevelEntryIds(array $rows): array
    {
        return array_map(static fn (EntryListRow $row): int => $row->entry->requireId(), $rows);
    }
}
