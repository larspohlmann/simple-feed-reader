<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

final readonly class UnreadMemberModel
{
    public function __construct(
        public int $entryId,
        public \DateTimeImmutable $joinedAt,
        public \DateTimeImmutable $effectiveDate,
    ) {
    }

    /**
     * @param array<int, self> $members
     *
     * @return list<int>
     */
    public static function collectEntryIds(array $members): array
    {
        return array_values(array_map(static fn (self $member): int => $member->entryId, $members));
    }
}
