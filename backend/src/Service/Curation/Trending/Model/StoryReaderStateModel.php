<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/** Where one reader stands with a Trending story: opened any of it, follows it, and which of its members are unread. */
final readonly class StoryReaderStateModel
{
    /** @param list<int> $unreadEntryIds as the story's page counts them, by ascending id */
    public function __construct(public bool $viewed, public bool $followed, public array $unreadEntryIds)
    {
    }

    /** @param list<UnreadMemberModel> $unreadMembers */
    public static function fromUnreadMembers(bool $viewed, bool $followed, array $unreadMembers): self
    {
        return new self(
            $viewed,
            $followed,
            array_map(static fn (UnreadMemberModel $member): int => $member->entryId, $unreadMembers),
        );
    }
}
