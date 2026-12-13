<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Entity\Feed;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;

/** What a parsed entry is given before it is stored: its platform's rules first, then the body's own-site link. */
final readonly class IncomingEntryRules
{
    public function __construct(
        private PlatformEntryRules $platformRules,
        private BodySiteDiscussion $bodySiteDiscussion,
    ) {
    }

    public function apply(ParsedEntryModel $entry, Feed $feed): ParsedEntryModel
    {
        return $this->bodySiteDiscussion->apply($this->platformRules->apply($entry), $feed);
    }
}
