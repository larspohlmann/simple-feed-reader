<?php

declare(strict_types=1);

namespace App\Service\Social\Social\Model;

use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedFeedModel;
use App\Service\Social\Completion\Model\KnownSharesModel;

final readonly class TimelinePageModel
{
    public function __construct(
        public ParsedFeedModel $parsed,
        public KnownSharesModel $knownShares,
        public ?string $newestId,
        /** @var array<string, string> the answering server's id of each reply's parent the page lacks, by entry guid */
        public array $unresolvedParentIds = [],
    ) {
    }

    /**
     * No title or site: EntryIngestor keeps what the private feed was created with only while the page names none.
     *
     * @param list<ParsedEntryModel> $entries
     */
    public static function fromEntries(array $entries, KnownSharesModel $knownShares, ?string $newestId): self
    {
        return new self(new ParsedFeedModel(null, null, null, null, $entries), $knownShares, $newestId);
    }

    /** @param array<string, string> $unresolvedParentIds */
    #[\NoDiscard]
    public function withUnresolvedParentIds(array $unresolvedParentIds): self
    {
        return clone($this, ['unresolvedParentIds' => $unresolvedParentIds]);
    }

    /**
     * Each entry named gains its parent's web address, and is resolved.
     *
     * @param array<string, string> $parentUrls by entry guid
     */
    #[\NoDiscard]
    public function withParentUrls(array $parentUrls): self
    {
        $entries = array_map(
            static fn (ParsedEntryModel $entry): ParsedEntryModel => isset($parentUrls[$entry->guid])
                ? $entry->withParentUrl($parentUrls[$entry->guid])
                : $entry,
            $this->parsed->entries,
        );

        return clone($this, [
            'parsed' => $this->parsed->withEntries($entries),
            'unresolvedParentIds' => array_diff_key($this->unresolvedParentIds, $parentUrls),
        ]);
    }
}
