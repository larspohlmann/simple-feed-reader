<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use App\Entity\Entry;
use App\Repository\EntryCategoryRepository;
use App\Repository\MutedEntryRepository;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Rule\Factory\EntryTextFactory;
use App\Service\Library\Rule\Model\EntryTextModel;
use App\Service\Library\Rule\Model\MatchableEntryModel;
use App\Service\Library\Rule\Model\MutedEntryRowModel;
use App\Service\Library\Rule\Model\RuleModel;

/** Writes the muted_entry rows of flushed entries; a row names the user's lowest-id rule that matches. */
final readonly class RuleMatcher
{
    public function __construct(
        private RuleCandidateRepository $candidates,
        private RuleRepository $rules,
        private MutedEntryRepository $mutedEntries,
        private EntryCategoryRepository $entryCategories,
        private EntryTextFactory $textFactory,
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
        $subscriberIds = $this->candidates->findSubscriberIdsWithRulesByFeedIds(self::collectFeedIds($entries));
        if ($subscriberIds === []) {
            return [];
        }
        $rulesByUser = $this->findRulesByUser(array_values(array_unique(array_merge(...array_values($subscriberIds)))));
        $labels = $this->findCategoryLabels(
            self::collectEntryIds($entries),
            array_merge(...$rulesByUser),
        );
        $rows = [];
        foreach ($entries as $entry) {
            $rules = array_merge(...array_map(
                static fn (int $userId): array => $rulesByUser[$userId] ?? [],
                $subscriberIds[$entry->getFeed()->requireId()] ?? [],
            ));
            array_push($rows, ...$this->findRows(
                $rules,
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
     * @param list<RuleModel> $rules one user's, lowest id first
     * @param list<MatchableEntryModel> $entries
     *
     * @return int the rows written
     */
    public function matchRules(array $rules, array $entries): int
    {
        if ($rules === []) {
            return 0;
        }
        $labels = $this->findCategoryLabels(
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
            $rules,
        );
        $rows = [];
        foreach ($entries as $entry) {
            array_push($rows, ...$this->findRows($rules, $entry, $labels[$entry->entryId] ?? []));
        }

        return $this->insert($rows);
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<int, list<RuleModel>> keyed by user id, each list lowest id first
     */
    private function findRulesByUser(array $userIds): array
    {
        $rulesByUser = [];
        foreach ($this->rules->findModelsForUsers($userIds) as $rule) {
            $rulesByUser[$rule->userId][] = $rule;
        }

        return $rulesByUser;
    }

    /**
     * @param list<int> $entryIds
     * @param list<RuleModel> $rules
     *
     * @return array<int, list<string>> the feed-declared labels by entry id; empty without a Category rule
     */
    private function findCategoryLabels(array $entryIds, array $rules): array
    {
        return EntryTextFactory::readsCategories($rules)
            ? $this->entryCategories->labelsByEntryIds($entryIds)
            : [];
    }

    /** @param list<MutedEntryRowModel> $rows */
    private function insert(array $rows): int
    {
        return $this->mutedEntries->insertMissing($rows, $this->clock->now());
    }

    /**
     * @param list<RuleModel> $rules each user's lowest id first
     * @param list<string> $categoryLabels
     *
     * @return list<MutedEntryRowModel> one per user with a matching rule, naming the first of them
     */
    private function findRows(array $rules, MatchableEntryModel $entry, array $categoryLabels): array
    {
        $rules = array_values(array_filter(
            $rules,
            static fn (RuleModel $rule): bool => $rule->isForFeed($entry->feedId),
        ));
        if ($rules === []) {
            return [];
        }

        return self::collectFirstMatches($rules, $this->textFactory->buildForRules($entry, $rules, $categoryLabels));
    }

    /**
     * @param list<RuleModel> $rules
     *
     * @return list<MutedEntryRowModel>
     */
    private static function collectFirstMatches(array $rules, EntryTextModel $text): array
    {
        $rows = [];
        foreach ($rules as $rule) {
            if (!isset($rows[$rule->userId]) && $rule->isMatchedBy($text)) {
                $rows[$rule->userId] = new MutedEntryRowModel($rule->userId, $text->entryId, $rule->id);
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
