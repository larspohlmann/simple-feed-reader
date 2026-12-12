<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Model;

use App\Entity\User;
use App\Enum\FeedLanguage;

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
}
