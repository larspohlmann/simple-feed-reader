<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Model;

use App\Entity\Entry;
use App\Entity\SharedLink;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Enum\SummarySource;

/** One ask for a summary: the text the reader is shown, and the language to answer in when it is known. */
final readonly class SummaryRequestModel
{
    public function __construct(
        public User $user,
        public SummaryTargetModel $target,
        public string $title,
        public string $sourceText,
        public ?FeedLanguage $language,
    ) {
    }

    public static function forEntry(User $user, Entry $entry, SummarySource $source, string $sourceText): self
    {
        return new self(
            $user,
            SummaryTargetModel::forEntry($entry, $source),
            $entry->getTitle(),
            $sourceText,
            $entry->getText()->getLanguage(),
        );
    }

    public static function forLink(User $user, SharedLink $link, string $sourceText): self
    {
        return new self($user, SummaryTargetModel::forLink($link), $link->preview()->title, $sourceText, null);
    }
}
