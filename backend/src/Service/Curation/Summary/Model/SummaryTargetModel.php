<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Model;

use App\Entity\Entry;
use App\Entity\SharedLink;
use App\Enum\SummarySource;

/** What one summary is of: an article read from a source, or a link-reader page, which has no source. */
final readonly class SummaryTargetModel
{
    private function __construct(
        public ?Entry $entry,
        public ?SharedLink $sharedLink,
        public ?SummarySource $source,
    ) {
    }

    public static function forEntry(Entry $entry, SummarySource $source): self
    {
        return new self($entry, null, $source);
    }

    public static function forLink(SharedLink $sharedLink): self
    {
        return new self(null, $sharedLink, null);
    }

    /** "entry-{id}" or "link-{id}": which article this is, among every summary target. */
    public function key(): string
    {
        if (null !== $this->entry) {
            return 'entry-' . $this->entry->requireId();
        }
        if (null !== $this->sharedLink) {
            return 'link-' . $this->sharedLink->requireId();
        }

        throw new \LogicException('A summary target names an entry or a link.');
    }
}
