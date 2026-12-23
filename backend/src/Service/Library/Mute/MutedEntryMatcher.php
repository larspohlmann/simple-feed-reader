<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use App\Entity\Entry;
use App\Repository\EntryCategoryRepository;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Mute\Factory\MutedEntryTextFactory;
use App\Service\Library\Mute\Model\MatchableEntryModel;
use App\Service\Library\Mute\Model\MutedEntryRowModel;
use App\Service\Library\Mute\Model\MutedEntryTextModel;
use App\Service\Library\Mute\Model\MutedTermModel;

/** Writes the muted_entry rows of flushed entries; a row names the user's lowest-id term that matches. */
final readonly class MutedEntryMatcher
{
    public function __construct(
        private MutedTermCandidateRepository $candidates,
        private MutedTermRepository $mutedTerms,
        private MutedEntryRepository $mutedEntries,
        private EntryCategoryRepository $entryCategories,
        private MutedEntryTextFactory $textFactory,
        private NaiveUtcClock $clock,
    ) {
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int> the ids of the entries muted for any subscriber of their feed
     */
    public function matchArrived(array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $subscriberIds = $this->candidates->findMutingSubscriberIdsByFeedIds(self::collectFeedIds($entries));
        if ($subscriberIds === []) {
            return [];
        }
        $termsByUser = $this->findTermsByUser(array_values(array_unique(array_merge(...array_values($subscriberIds)))));
        $labels = $this->findCategoryLabels(
            self::collectEntryIds($entries),
            array_merge(...$termsByUser),
        );
        $rows = [];
        foreach ($entries as $entry) {
            $terms = array_merge(...array_map(
                static fn (int $userId): array => $termsByUser[$userId] ?? [],
                $subscriberIds[$entry->getFeed()->requireId()] ?? [],
            ));
            array_push($rows, ...$this->findRows(
                $terms,
                MatchableEntryModel::fromEntry($entry),
                $labels[$entry->requireId()] ?? [],
            ));
        }
        $this->insert($rows);

        return array_values(array_unique(array_map(static fn (MutedEntryRowModel $row): int => $row->entryId, $rows)));
    }

    /** @param list<Entry> $entries entries whose text changed */
    public function rematch(array $entries): void
    {
        $this->mutedEntries->deleteForEntries(self::collectEntryIds($entries));
        $this->matchArrived($entries);
    }

    /**
     * @param list<MutedTermModel> $terms one user's, lowest id first
     * @param list<MatchableEntryModel> $entries
     *
     * @return int the rows written
     */
    public function matchTerms(array $terms, array $entries): int
    {
        if ($terms === []) {
            return 0;
        }
        $labels = $this->findCategoryLabels(
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
            $terms,
        );
        $rows = [];
        foreach ($entries as $entry) {
            array_push($rows, ...$this->findRows($terms, $entry, $labels[$entry->entryId] ?? []));
        }

        return $this->insert($rows);
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<int, list<MutedTermModel>> keyed by user id, each list lowest id first
     */
    private function findTermsByUser(array $userIds): array
    {
        $termsByUser = [];
        foreach ($this->mutedTerms->findModelsForUsers($userIds) as $term) {
            $termsByUser[$term->userId][] = $term;
        }

        return $termsByUser;
    }

    /**
     * @param list<int> $entryIds
     * @param list<MutedTermModel> $terms
     *
     * @return array<int, list<string>> the feed-declared labels by entry id; empty without a Category term
     */
    private function findCategoryLabels(array $entryIds, array $terms): array
    {
        return MutedEntryTextFactory::readsCategories($terms)
            ? $this->entryCategories->labelsByEntryIds($entryIds)
            : [];
    }

    /** @param list<MutedEntryRowModel> $rows */
    private function insert(array $rows): int
    {
        return $this->mutedEntries->insertMissing($rows, $this->clock->now());
    }

    /**
     * @param list<MutedTermModel> $terms each user's lowest id first
     * @param list<string> $categoryLabels
     *
     * @return list<MutedEntryRowModel> one per user with a matching term, naming the first of them
     */
    private function findRows(array $terms, MatchableEntryModel $entry, array $categoryLabels): array
    {
        $terms = array_values(array_filter(
            $terms,
            static fn (MutedTermModel $term): bool => $term->isForFeed($entry->feedId),
        ));
        if ($terms === []) {
            return [];
        }

        return self::collectFirstMatches($terms, $this->textFactory->buildForTerms($entry, $terms, $categoryLabels));
    }

    /**
     * @param list<MutedTermModel> $terms
     *
     * @return list<MutedEntryRowModel>
     */
    private static function collectFirstMatches(array $terms, MutedEntryTextModel $text): array
    {
        $rows = [];
        foreach ($terms as $term) {
            if (!isset($rows[$term->userId]) && $term->isMatchedBy($text)) {
                $rows[$term->userId] = new MutedEntryRowModel($term->userId, $text->entryId, $term->id);
            }
        }

        return array_values($rows);
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private static function collectEntryIds(array $entries): array
    {
        return array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private static function collectFeedIds(array $entries): array
    {
        return array_values(array_unique(array_map(
            static fn (Entry $entry): int => $entry->getFeed()->requireId(),
            $entries,
        )));
    }
}
