<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

final readonly class FollowedStoryModel
{
    /**
     * @param list<int> $unreadEntryIds
     * @param list<int> $newEntryIds the unread ones that joined since the reader last opened the story
     */
    public function __construct(
        public FollowedStoryRowModel $row,
        public bool $quiet,
        public array $unreadEntryIds,
        public array $newEntryIds,
    ) {
    }

    /** @param list<UnreadMemberModel> $unreadMembers */
    public static function fromUnreadMembers(FollowedStoryRowModel $row, bool $quiet, array $unreadMembers): self
    {
        $newMembers = array_filter(
            $unreadMembers,
            static fn (UnreadMemberModel $member): bool => $member->joinedAt > $row->lastOpenedAt,
        );

        return new self($row, $quiet, self::collectEntryIds($unreadMembers), self::collectEntryIds($newMembers));
    }

    /**
     * @param array<int, UnreadMemberModel> $members
     *
     * @return list<int>
     */
    private static function collectEntryIds(array $members): array
    {
        return array_values(array_map(static fn (UnreadMemberModel $member): int => $member->entryId, $members));
    }
}
