<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Factory;

use App\Service\Library\Mute\AuthorHandles;
use App\Service\Library\Mute\Model\MatchableEntryModel;
use App\Service\Library\Mute\Model\MutedEntryTextModel;
use App\Service\Library\Mute\Support\MutedTermText;

final readonly class MutedEntryTextFactory
{
    public function __construct(
        private AuthorHandles $authorHandles,
    ) {
    }

    public function fromMatchableEntry(MatchableEntryModel $entry): MutedEntryTextModel
    {
        return new MutedEntryTextModel(
            $entry->entryId,
            $entry->feedId,
            MutedTermText::buildEntryWords($entry->title, $entry->summary),
            $this->authorHandles->findHandle($entry),
        );
    }
}
