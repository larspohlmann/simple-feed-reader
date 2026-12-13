<?php

declare(strict_types=1);

namespace App\Service\Library\EntryList\Pass;

use App\Entity\Entry;
use App\Entity\LemmyPost;
use App\Enum\VoteScore;

final readonly class LemmyPageFacts
{
    /**
     * @param array<int, LemmyPost> $postsByItemId
     * @param array<int, VoteScore> $votesByItemId
     * @param array<int, Entry> $ownEntries by entry id
     */
    public function __construct(
        private array $postsByItemId,
        private array $votesByItemId,
        private array $ownEntries,
    ) {
    }

    public function findPost(Entry $entry): ?LemmyPost
    {
        return $this->findByItemId($this->postsByItemId, $entry);
    }

    public function findVote(Entry $entry): ?VoteScore
    {
        return $this->findByItemId($this->votesByItemId, $entry);
    }

    public function isOwn(Entry $entry): bool
    {
        return isset($this->ownEntries[$entry->requireId()]);
    }

    /**
     * @template TFact
     *
     * @param array<int, TFact> $factsByItemId
     *
     * @return TFact|null
     */
    private function findByItemId(array $factsByItemId, Entry $entry): mixed
    {
        $itemId = $entry->getCanonicalItemId();

        return null === $itemId ? null : ($factsByItemId[$itemId] ?? null);
    }
}
