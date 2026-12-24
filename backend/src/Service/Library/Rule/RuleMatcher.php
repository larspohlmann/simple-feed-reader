<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use App\Entity\Entry;
use App\Repository\EntryCategoryRepository;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Service\Library\Rule\Factory\EntryTextFactory;
use App\Service\Library\Rule\Model\EntryTextModel;
use App\Service\Library\Rule\Model\MatchableEntryModel;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\RuleModel;

/** Matches flushed entries; of a user's rules with one action, the lowest-id one that matches counts for an entry. */
final readonly class RuleMatcher
{
    public function __construct(
        private RuleCandidateRepository $candidates,
        private RuleRepository $rules,
        private EntryCategoryRepository $entryCategories,
        private EntryTextFactory $textFactory,
        private RuleActions $actions,
    ) {
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<RuleMatchModel> for every subscriber of their feeds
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
        $matches = [];
        foreach ($entries as $entry) {
            $rules = array_merge(...array_map(
                static fn (int $userId): array => $rulesByUser[$userId] ?? [],
                $subscriberIds[$entry->getFeed()->requireId()] ?? [],
            ));
            array_push($matches, ...$this->findMatches(
                $rules,
                MatchableEntryModel::fromEntry($entry),
                $labels[$entry->requireId()] ?? [],
            ));
        }
        $this->actions->apply($matches);

        return $matches;
    }

    /** @param list<Entry> $entries entries whose text changed */
    public function rematch(array $entries): void
    {
        $this->actions->forgetEntries(self::collectEntryIds($entries));
        $this->matchArrived($entries);
    }

    /**
     * @param list<RuleModel> $rules one user's, lowest id first
     * @param list<MatchableEntryModel> $entries
     *
     * @return int the results stored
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
        $matches = [];
        foreach ($entries as $entry) {
            array_push($matches, ...$this->findMatches($rules, $entry, $labels[$entry->entryId] ?? []));
        }

        return $this->actions->apply($matches);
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

    /**
     * @param list<RuleModel> $rules each user's lowest id first
     * @param list<string> $categoryLabels
     *
     * @return list<RuleMatchModel> one per user and action with a matching rule, naming the first of them
     */
    private function findMatches(array $rules, MatchableEntryModel $entry, array $categoryLabels): array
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
     * @return list<RuleMatchModel>
     */
    private static function collectFirstMatches(array $rules, EntryTextModel $text): array
    {
        $matches = [];
        foreach ($rules as $rule) {
            $outcomeKey = $rule->buildOutcomeKey();
            if (!isset($matches[$outcomeKey]) && $rule->isMatchedBy($text)) {
                $matches[$outcomeKey] = new RuleMatchModel($rule, $text->entryId);
            }
        }

        return array_values($matches);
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
