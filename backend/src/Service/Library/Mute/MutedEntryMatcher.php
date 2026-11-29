<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use App\Entity\Entry;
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
        $rows = [];
        foreach ($entries as $entry) {
            $userIds = $subscriberIds[$entry->getFeed()->requireId()] ?? [];
            if ($userIds === []) {
                continue;
            }
            $text = $this->textFactory->fromMatchableEntry(MatchableEntryModel::fromEntry($entry));
            foreach ($userIds as $userId) {
                $row = self::findRow($termsByUser[$userId] ?? [], $text);
                if (null !== $row) {
                    $rows[] = $row;
                }
            }
        }
        $this->insert($rows);

        return array_values(array_unique(array_map(static fn (MutedEntryRowModel $row): int => $row->entryId, $rows)));
    }

    /** @param list<Entry> $entries entries whose text changed */
    public function rematch(array $entries): void
    {
        $entryIds = array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
        $this->mutedEntries->deleteForEntries($entryIds);
        $this->matchArrived($entries);
    }

    /**
     * @param list<MatchableEntryModel> $entries
     *
     * @return int the rows written
     */
    public function matchForUser(int $userId, array $entries): int
    {
        return $this->matchTerms($this->findTermsByUser([$userId])[$userId] ?? [], $entries);
    }

    /**
     * @param list<MatchableEntryModel> $entries
     *
     * @return int the rows written
     */
    public function matchTerm(MutedTermModel $term, array $entries): int
    {
        return $this->matchTerms([$term], $entries);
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
        $rows = [];
        foreach ($entries as $entry) {
            $row = self::findRow($terms, $this->textFactory->fromMatchableEntry($entry));
            if (null !== $row) {
                $rows[] = $row;
            }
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
        foreach ($this->mutedTerms->findForUsers($userIds) as $term) {
            $model = MutedTermModel::fromTerm($term);
            $termsByUser[$model->userId][] = $model;
        }

        return $termsByUser;
    }

    /** @param list<MutedEntryRowModel> $rows */
    private function insert(array $rows): int
    {
        return $this->mutedEntries->insertMissing($rows, $this->clock->now());
    }

    /** @param list<MutedTermModel> $terms */
    private static function findRow(array $terms, MutedEntryTextModel $text): ?MutedEntryRowModel
    {
        foreach ($terms as $term) {
            if ($term->isMatchedBy($text)) {
                return new MutedEntryRowModel($term->userId, $text->entryId, $term->id);
            }
        }

        return null;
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
