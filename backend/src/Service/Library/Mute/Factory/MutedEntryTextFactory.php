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
     * Builds only what the terms read: the words for a Words term, the title for a Title term, the handle for an
     * Account term.
     *
     * @param list<MutedTermModel> $terms
     */
    public function buildForTerms(MatchableEntryModel $entry, array $terms): MutedEntryTextModel
    {
        return new MutedEntryTextModel(
            $entry->entryId,
            self::hasKind($terms, MutedTermKind::Words)
                ? MutedTermText::buildEntryWords($entry->title, $entry->summary)
                : '',
            self::hasKind($terms, MutedTermKind::Title) ? MutedTermText::buildEntryTitle($entry->title) : '',
            self::hasKind($terms, MutedTermKind::Account)
                ? $this->authorHandles->findHandle($entry->network, $entry->authorUrl)
                : null,
        );
    }

    /** @param list<MutedTermModel> $terms */
    private static function hasKind(array $terms, MutedTermKind $kind): bool
    {
        foreach ($terms as $term) {
            if ($kind === $term->kind) {
                return true;
            }
        }

        return false;
    }
}
