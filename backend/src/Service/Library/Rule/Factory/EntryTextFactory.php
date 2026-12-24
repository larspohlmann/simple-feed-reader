<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Factory;

use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Model\EntryTextModel;
use App\Service\Library\Rule\Model\MatchableEntryModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Service\Library\Rule\Support\RuleText;
use App\Service\Social\AuthorHandle\AuthorHandles;

final readonly class EntryTextFactory
{
    public function __construct(
        private AuthorHandles $authorHandles,
    ) {
    }

    /**
     * @param list<RuleModel> $rules
     * @param list<string> $categoryLabels
     */
    public function buildForRules(MatchableEntryModel $entry, array $rules, array $categoryLabels): EntryTextModel
    {
        $readsSummary = self::hasKind($rules, RuleConditionKind::Words);
        $readsTitle = $readsSummary || self::hasKind($rules, RuleConditionKind::Title);

        return new EntryTextModel(
            $entry->entryId,
            $readsTitle ? RuleText::buildEntryTitle($entry->title) : '',
            $readsSummary ? RuleText::buildEntrySummary($entry->summary) : '',
            self::hasKind($rules, RuleConditionKind::Account)
                ? $this->authorHandles->findHandle($entry->network, $entry->authorUrl)
                : null,
            self::readsCategories($rules)
                ? array_map(RuleText::normalizeWords(...), $categoryLabels)
                : [],
        );
    }

    /** @param list<RuleModel> $rules */
    public static function readsCategories(array $rules): bool
    {
        return self::hasKind($rules, RuleConditionKind::Category);
    }

    /** @param list<RuleModel> $rules */
    private static function hasKind(array $rules, RuleConditionKind $kind): bool
    {
        return array_any($rules, static fn (RuleModel $rule): bool => $kind === $rule->kind);
    }
}
