<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\TrendingStoryEntryListRepository;
use App\Service\Curation\Trending\Model\UnreadMemberModel;
use App\Service\Outbound\Mail\Digest\Model\DigestMatchesModel;

/**
 * The digest's read of followed stories: the unread articles that joined each story since the last send, whenever
 * they were published, capped for one email section.
 */
final readonly class DigestStoryEntryFinder
{
    /** The most entries one story contributes to a single digest. */
    public const int PER_STORY = 10;

    public function __construct(
        private TrendingStoryEntryListRepository $members,
        private EntryListRepository $entries,
    ) {
    }

    /**
     * @param list<int> $storyIds
     *
     * @return array<int, DigestMatchesModel> by story id; a story with nothing new has no key
     */
    public function findJoinedSince(int $userId, array $storyIds, \DateTimeImmutable $since): array
    {
        $matchesByStory = [];
        foreach ($this->members->findUnreadMembersByStory($userId, $storyIds) as $storyId => $unread) {
            $joined = $this->pickNewestJoinedSince($unread, $since);
            if ($joined === []) {
                continue;
            }

            $newestIds = UnreadMemberModel::collectEntryIds(\array_slice($joined, 0, self::PER_STORY));
            $matchesByStory[$storyId] = new DigestMatchesModel(
                $this->orderRowsAs($newestIds, $this->entries->findCompletionRowsForUser($userId, $newestIds)),
                \count($joined),
            );
        }

        return $matchesByStory;
    }

    /**
     * @param list<UnreadMemberModel> $members
     *
     * @return list<UnreadMemberModel> latest joined first, the newest article first among those that joined together
     */
    private function pickNewestJoinedSince(array $members, \DateTimeImmutable $since): array
    {
        $joined = array_values(array_filter(
            $members,
            static fn (UnreadMemberModel $member): bool => $member->joinedAt > $since,
        ));
        usort(
            $joined,
            static fn (UnreadMemberModel $left, UnreadMemberModel $right): int
                => [$right->joinedAt, $right->effectiveDate, $right->entryId]
                    <=> [$left->joinedAt, $left->effectiveDate, $left->entryId],
        );

        return $joined;
    }

    /**
     * @param list<int>          $entryIds
     * @param list<EntryListRow> $rows
     *
     * @return list<EntryListRow> in the order of $entryIds; an id without a row is left out
     */
    private function orderRowsAs(array $entryIds, array $rows): array
    {
        $rowsById = [];
        foreach ($rows as $row) {
            $rowsById[$row->entry->requireId()] = $row;
        }
        $ordered = [];
        foreach ($entryIds as $entryId) {
            if (isset($rowsById[$entryId])) {
                $ordered[] = $rowsById[$entryId];
            }
        }

        return $ordered;
    }
}
