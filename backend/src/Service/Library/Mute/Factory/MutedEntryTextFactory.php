<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Factory;

use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Model\MatchableEntryModel;
use App\Service\Library\Mute\Model\MutedEntryTextModel;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Service\Library\Mute\Support\MutedTermText;
use App\Service\Social\AuthorHandle\AuthorHandles;

final readonly class MutedEntryTextFactory
{
    public function __construct(
        private AuthorHandles $authorHandles,
    ) {
    }

    /**
     * @param list<MutedTermModel> $terms
     * @param list<string> $categoryLabels
     */
    public function buildForTerms(MatchableEntryModel $entry, array $terms, array $categoryLabels): MutedEntryTextModel
    {
        $readsSummary = self::hasKind($terms, MutedTermKind::Words);
        $readsTitle = $readsSummary || self::hasKind($terms, MutedTermKind::Title);

        return new MutedEntryTextModel(
            $entry->entryId,
            $readsTitle ? MutedTermText::buildEntryTitle($entry->title) : '',
            $readsSummary ? MutedTermText::buildEntrySummary($entry->summary) : '',
            self::hasKind($terms, MutedTermKind::Account)
                ? $this->authorHandles->findHandle($entry->network, $entry->authorUrl)
                : null,
            self::readsCategories($terms)
                ? array_map(MutedTermText::normalizeWords(...), $categoryLabels)
                : [],
        );
    }

    /** @param list<MutedTermModel> $terms */
    public static function readsCategories(array $terms): bool
    {
        return self::hasKind($terms, MutedTermKind::Category);
    }

    /** @param list<MutedTermModel> $terms */
    private static function hasKind(array $terms, MutedTermKind $kind): bool
    {
        return array_any($terms, static fn (MutedTermModel $term): bool => $kind === $term->kind);
    }
}
