<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Model;

use App\Entity\Entry;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Enum\SummarySource;

/** One ask for a summary: the text the reader is shown, and the language to answer in when it is known. */
final readonly class SummaryRequestModel
{
    public function __construct(
        public User $user,
        public SummaryTarget $target,
        public string $title,
        public string $sourceText,
        public ?FeedLanguage $language,
    ) {
    }

    public static function forEntry(User $user, Entry $entry, SummarySource $source, string $sourceText): self
    {
        return self::forTarget($user, SummaryTarget::forEntry($entry, $source), $sourceText);
    }

    public static function forTarget(User $user, SummaryTarget $target, string $sourceText): self
    {
        return new self($user, $target, $target->title(), $sourceText, $target->language());
    }
}
