<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Entity\Entry;
use App\Enum\SocialNetwork;

/** The fields of an entry a muted term reads, so a backfill or re-match never hydrates the entry and its body. */
final readonly class MatchableEntryModel
{
    public function __construct(
        public int $entryId,
        public int $feedId,
        public string $title,
        public ?string $summary,
        public ?SocialNetwork $network,
        public ?string $authorUrl,
    ) {
    }

    public static function fromEntry(Entry $entry): self
    {
        return new self(
            $entry->requireId(),
            $entry->getFeed()->requireId(),
            $entry->getTitle(),
            $entry->getText()->getSummary(),
            $entry->getFeed()->getNetwork(),
            $entry->getAuthor()->getProfileUrl(),
        );
    }
}
