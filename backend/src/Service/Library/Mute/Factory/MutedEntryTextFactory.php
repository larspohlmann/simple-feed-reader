<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Factory;

use App\Entity\Entry;
use App\Service\Library\Mute\AuthorHandles;
use App\Service\Library\Mute\Model\MutedEntryTextModel;
use App\Service\Library\Mute\Support\MutedTermText;

final readonly class MutedEntryTextFactory
{
    public function __construct(
        private AuthorHandles $authorHandles,
    ) {
    }

    public function fromEntry(Entry $entry): MutedEntryTextModel
    {
        return new MutedEntryTextModel(
            $entry->requireId(),
            $entry->getFeed()->requireId(),
            MutedTermText::buildEntryWords($entry->getTitle(), $entry->getText()->getSummary()),
            $this->authorHandles->findHandle($entry),
        );
    }
}
