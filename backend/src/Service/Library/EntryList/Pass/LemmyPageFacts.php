<?php

declare(strict_types=1);

namespace App\Service\Library\EntryList\Pass;

use App\Entity\Entry;
use App\Entity\LemmyPost;
use App\Enum\VoteScore;

/** What one page of entries knows about its Lemmy posts: each item's stored post and vote, and the reader's own. */
final readonly class LemmyPageFacts
{
    /**
     * @param array<int, LemmyPost> $postsByItemId
     * @param array<int, VoteScore> $votesByItemId
     * @param array<int, true> $ownEntryIds
     */
    public function __construct(
        private array $postsByItemId,
        private array $votesByItemId,
        private array $ownEntryIds,
    ) {
    }

    public function findPost(Entry $entry): ?LemmyPost
    {
        $itemId = $entry->getCanonicalItemId();

        return null === $itemId ? null : ($this->postsByItemId[$itemId] ?? null);
    }

    public function findVote(Entry $entry): ?VoteScore
    {
        $itemId = $entry->getCanonicalItemId();

        return null === $itemId ? null : ($this->votesByItemId[$itemId] ?? null);
    }

    public function isOwn(Entry $entry): bool
    {
        return isset($this->ownEntryIds[$entry->requireId()]);
    }
}
