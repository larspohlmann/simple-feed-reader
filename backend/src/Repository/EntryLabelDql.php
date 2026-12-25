<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryLabel;
use App\Entity\EntryLabelRule;
use App\Entity\Rule;

/**
 * What the lists ask of the reader's own labels; the caller binds :user, and :labelScopeId for one label.
 * With two label subqueries MySQL can join in, some of its plans list a post once per label. So a query takes one,
 * buildCandidateCondition(); an EXISTS or NOT EXISTS from here belongs behind an OR, behind a NOT or in a CASE.
 */
final class EntryLabelDql
{
    private function __construct()
    {
    }

    /** Any label of the reader without a scope, else the one of the scope. */
    public static function buildLabeledCondition(EntryAliases $aliases, ?LabelScope $scope): string
    {
        return $aliases->isPrimary()
            ? self::buildCandidateCondition($aliases, $scope)
            : self::buildCountedCondition($aliases, $scope);
    }

    public static function buildUnlabeledCondition(EntryAliases $aliases): string
    {
        return 'NOT ' . self::buildCountedCondition($aliases, null);
    }

    /** A rule in the digest set the label :labelScopeId on the entry. Counted, so that MySQL has nothing to join in. */
    public static function buildDigestRuleCondition(EntryAliases $aliases): string
    {
        $ruleRow = 'digestRuleRow' . ucfirst($aliases->entry);
        $rule = 'digestRule' . ucfirst($aliases->entry);

        return \sprintf(
            '((SELECT COUNT(%3$s.id) FROM %1$s %2$s JOIN %2$s.rule %3$s'
            . ' WHERE %2$s.entry = %4$s AND %3$s.label = :labelScopeId AND %3$s.includeInDigest = true) > 0)',
            EntryLabelRule::class,
            $ruleRow,
            $rule,
            $aliases->entry,
        );
    }

    /**
     * Leaves out the labels a rule set. $aliasPrefix keeps the subquery aliases apart from another use of this
     * condition on the same entry alias.
     */
    public static function buildHandLabeledCondition(string $entryAlias, string $aliasPrefix = ''): string
    {
        $entryLabel = EntryAliases::buildPrefixed($aliasPrefix, 'handEntryLabel') . ucfirst($entryAlias);
        $label = EntryAliases::buildPrefixed($aliasPrefix, 'handLabel') . ucfirst($entryAlias);

        return \sprintf(
            'EXISTS (SELECT 1 FROM %1$s %2$s JOIN %2$s.label %3$s'
            . ' WHERE %2$s.entry = %4$s AND %3$s.user = :user AND %2$s.byHand = true)',
            EntryLabel::class,
            $entryLabel,
            $label,
            $entryAlias,
        );
    }

    /** When the reader last labelled the entry; $aliasPrefix keeps a second copy's subquery aliases apart. */
    public static function buildLatestInstant(EntryAliases $aliases, string $aliasPrefix = ''): string
    {
        $entryLabel = EntryAliases::buildPrefixed($aliasPrefix, 'latestEntryLabel');
        $label = EntryAliases::buildPrefixed($aliasPrefix, 'latestLabel');

        return \sprintf(
            '(SELECT MAX(%1$s.labeledAt) FROM %2$s %1$s JOIN %1$s.label %3$s'
            . ' WHERE %1$s.entry = %4$s AND %3$s.user = :user)',
            $entryLabel,
            EntryLabel::class,
            $label,
            $aliases->entry,
        );
    }

    /**
     * The entry carries the label of the EntryLabel row $rowAlias. No EXISTS: MySQL would start each cross-post lookup
     * from every entry with the label (700 ms instead of 50).
     */
    public static function buildSharedCondition(EntryAliases $aliases, string $rowAlias): string
    {
        return self::buildSharedFieldCondition(EntryLabel::class, 'label', 'sharing', $aliases, $rowAlias);
    }

    /** As buildSharedCondition(), for the rule of the EntryLabelRule row $rowAlias. */
    public static function buildSharedRuleCondition(EntryAliases $aliases, string $rowAlias): string
    {
        return self::buildSharedFieldCondition(EntryLabelRule::class, 'rule', 'sharingRule', $aliases, $rowAlias);
    }

    /**
     * Of the EntryLabel rows a reader has on one entry, true for one: a sum over them counts the entry once.
     * $aliasPrefix as in buildHandLabeledCondition().
     */
    public static function buildFirstRowCondition(string $rowAlias, string $aliasPrefix = ''): string
    {
        return \sprintf(
            'NOT EXISTS (SELECT 1 FROM %1$s %3$s JOIN %3$s.label %4$s WHERE %3$s.entry = %2$s.entry'
            . ' AND %4$s.user = :user AND %4$s.id < IDENTITY(%2$s.label))',
            EntryLabel::class,
            $rowAlias,
            EntryAliases::buildPrefixed($aliasPrefix, 'lowerRow'),
            EntryAliases::buildPrefixed($aliasPrefix, 'lowerLabel'),
        );
    }

    /**
     * Of the rules that set the label of the EntryLabel row $labelAlias on its entry, true for the EntryLabelRule row
     * $ruleAlias of one, and true without any: a sum over them counts the label once. The comparison with the label's
     * lowest rule spares most labels, which have one rule, the lookup.
     */
    public static function buildFirstRuleCondition(string $labelAlias, string $ruleAlias): string
    {
        return \sprintf(
            '(IDENTITY(%3$s.rule) = (SELECT MIN(lowestRule.id) FROM %4$s lowestRule'
            . ' WHERE lowestRule.label = %2$s.label)'
            . ' OR NOT EXISTS (SELECT 1 FROM %1$s lowerRuleRow JOIN lowerRuleRow.rule lowerRule'
            . ' WHERE lowerRuleRow.entry = %2$s.entry AND lowerRule.label = %2$s.label'
            . ' AND lowerRule.id < IDENTITY(%3$s.rule)))',
            EntryLabelRule::class,
            $labelAlias,
            $ruleAlias,
            Rule::class,
        );
    }

    /** When the scoped label was added to the entry; $aliasPrefix as in buildLatestInstant(). */
    public static function buildScopedInstant(EntryAliases $aliases, string $aliasPrefix = ''): string
    {
        $entryLabel = EntryAliases::buildPrefixed($aliasPrefix, 'scopedEntryLabel');

        return \sprintf(
            '(SELECT %1$s.labeledAt FROM %2$s %1$s WHERE %1$s.entry = %3$s AND %1$s.label = :labelScopeId)',
            $entryLabel,
            EntryLabel::class,
            $aliases->entry,
        );
    }

    /**
     * Uncorrelated, so the database can start from the labels. Not for a copy: there SQLite seeks every label for
     * every row (1.5 s instead of 40 ms).
     */
    private static function buildCandidateCondition(EntryAliases $aliases, ?LabelScope $scope): string
    {
        return \sprintf(
            '%1$s.id IN (SELECT IDENTITY(candidateLabel.entry) FROM %2$s candidateLabel'
            . ' JOIN candidateLabel.label ownLabel WHERE ownLabel.user = :user%3$s)',
            $aliases->entry,
            EntryLabel::class,
            $scope === null ? '' : ' AND ownLabel.id = :labelScopeId',
        );
    }

    private static function buildCountedCondition(EntryAliases $aliases, ?LabelScope $scope): string
    {
        $entryLabel = 'entryLabel' . ucfirst($aliases->entry);
        $label = 'label' . ucfirst($aliases->entry);

        return \sprintf(
            '((SELECT COUNT(%1$s.label) FROM %2$s %1$s JOIN %1$s.label %3$s'
            . ' WHERE %1$s.entry = %4$s AND %3$s.user = :user%5$s) > 0)',
            $entryLabel,
            EntryLabel::class,
            $label,
            $aliases->entry,
            $scope === null ? '' : \sprintf(' AND %s.id = :labelScopeId', $label),
        );
    }

    /** @param class-string<EntryLabel|EntryLabelRule> $rowClass */
    private static function buildSharedFieldCondition(
        string $rowClass,
        string $field,
        string $aliasPrefix,
        EntryAliases $aliases,
        string $rowAlias,
    ): string {
        return \sprintf(
            '(SELECT IDENTITY(%2$s.%5$s) FROM %1$s %2$s WHERE %2$s.entry = %3$s AND %2$s.%5$s = %4$s.%5$s)'
            . ' = IDENTITY(%4$s.%5$s)',
            $rowClass,
            $aliasPrefix . ucfirst($aliases->entry),
            $aliases->entry,
            $rowAlias,
            $field,
        );
    }
}
