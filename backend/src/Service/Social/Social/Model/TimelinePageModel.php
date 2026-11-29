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
        /** @var list<TimelineSelfReplyModel> */
        public array $selfReplies = [],
        /** @var array<string, string> the answering server's id of each reply's parent the page lacks, by entry guid */
        public array $unresolvedReplyParents = [],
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

    /** @param list<TimelineSelfReplyModel> $selfReplies */
    #[\NoDiscard]
    public function withSelfReplies(array $selfReplies): self
    {
        return clone($this, ['selfReplies' => $selfReplies]);
    }

    /** @param array<string, string> $unresolvedReplyParents */
    #[\NoDiscard]
    public function withUnresolvedReplyParents(array $unresolvedReplyParents): self
    {
        return clone($this, ['unresolvedReplyParents' => $unresolvedReplyParents]);
    }

    /**
     * Each entry named keeps its parent's web address in place of the server's id, and is resolved.
     *
     * @param array<string, string> $replyParents by entry guid
     */
    #[\NoDiscard]
    public function withReplyParents(array $replyParents): self
    {
        $entries = array_map(
            static fn (ParsedEntryModel $entry): ParsedEntryModel => isset($replyParents[$entry->guid])
                ? $entry->withReplyParent($replyParents[$entry->guid])
                : $entry,
            $this->parsed->entries,
        );

        return clone($this, [
            'parsed' => $this->parsed->withEntries($entries),
            'unresolvedReplyParents' => array_diff_key($this->unresolvedReplyParents, $replyParents),
        ]);
    }
}
