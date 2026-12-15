<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

use App\Repository\EntryListRow;

/** A page of the articles that share a story with an article or link, and how many there are in all. */
final readonly class RelatedStoryEntriesModel
{
    /** @param list<EntryListRow> $rows */
    public function __construct(
        public array $rows,
        public int $memberCount,
        public ?RelatedStoryModel $story,
    ) {
    }

    public static function none(): self
    {
        return new self([], 0, null);
    }

    /** @param list<EntryListRow> $rows */
    #[\NoDiscard]
    public function withRows(array $rows): self
    {
        return clone($this, ['rows' => $rows]);
    }
}
