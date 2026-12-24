<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryLabel;

/** What the lists ask of the reader's own labels; the caller binds :user, and :labelScopeId for one label. */
final class EntryLabelDql
{
    private function __construct()
    {
    }

    public static function exists(EntryAliases $aliases): string
    {
        return self::buildLabeledCondition($aliases->entry);
    }

    /** $aliasPrefix keeps the subquery aliases apart from another use of this condition on the same entry alias. */
    public static function buildLabeledCondition(string $entryAlias, string $aliasPrefix = ''): string
    {
        return \sprintf('EXISTS (%s)', self::buildLabelRowQuery($entryAlias, $aliasPrefix));
    }

    /** Leaves out the labels a rule set; $aliasPrefix as in buildLabeledCondition(). */
    public static function buildHandLabeledCondition(string $entryAlias, string $aliasPrefix = ''): string
    {
        return \sprintf(
            'EXISTS (%s AND %s.rule IS NULL)',
            self::buildLabelRowQuery($entryAlias, $aliasPrefix),
            self::buildLabelRowAlias($entryAlias, $aliasPrefix),
        );
    }

    /**
     * The same rule for the page's own entries: uncorrelated, so the database can start from the reader's labels. The
     * copy collapse needs exists(): with this one SQLite seeks every label for every row (1.5 s instead of 40 ms).
     */
    public static function buildLabeledByReaderCondition(EntryAliases $aliases): string
    {
        return \sprintf(
            '%1$s.id IN (SELECT IDENTITY(labeled.entry) FROM %2$s labeled'
            . ' JOIN labeled.label labeledWith WHERE labeledWith.user = :user)',
            $aliases->entry,
            EntryLabel::class,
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

    public static function buildScopedCondition(EntryAliases $aliases): string
    {
        return \sprintf(
            'EXISTS (SELECT 1 FROM %1$s %2$s JOIN %2$s.label %3$s WITH %3$s.user = :user'
            . ' WHERE %2$s.entry = %4$s AND %3$s.id = :labelScopeId)',
            EntryLabel::class,
            'entryLabel' . ucfirst($aliases->entry),
            'label' . ucfirst($aliases->entry),
            $aliases->entry,
        );
    }

    /**
     * The entry carries the label of the EntryLabel row $rowAlias, and for 'rule' that row's rule set it. No EXISTS:
     * MySQL would start each cross-post lookup from every entry with the label (700 ms instead of 50).
     *
     * @param 'label'|'rule' $sharedField
     */
    public static function buildSharedCondition(EntryAliases $aliases, string $sharedField, string $rowAlias): string
    {
        $sharing = 'sharing' . ucfirst($aliases->entry);

        return \sprintf(
            '(SELECT IDENTITY(%2$s.%4$s) FROM %1$s %2$s WHERE %2$s.entry = %3$s AND %2$s.label = %5$s.label)'
            . ' = IDENTITY(%5$s.%4$s)',
            EntryLabel::class,
            $sharing,
            $aliases->entry,
            $sharedField,
            $rowAlias,
        );
    }

    /**
     * Of the EntryLabel rows a reader has on one entry, true for one: a sum over them counts the entry once.
     * $aliasPrefix as in buildLabeledCondition().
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

    private static function buildLabelRowQuery(string $entryAlias, string $aliasPrefix): string
    {
        return \sprintf(
            'SELECT 1 FROM %1$s %2$s JOIN %2$s.label %3$s WHERE %2$s.entry = %4$s AND %3$s.user = :user',
            EntryLabel::class,
            self::buildLabelRowAlias($entryAlias, $aliasPrefix),
            EntryAliases::buildPrefixed($aliasPrefix, 'readerLabel') . ucfirst($entryAlias),
            $entryAlias,
        );
    }

    private static function buildLabelRowAlias(string $entryAlias, string $aliasPrefix): string
    {
        return EntryAliases::buildPrefixed($aliasPrefix, 'readerEntryLabel') . ucfirst($entryAlias);
    }
}
