<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\DigestSource;

use App\Repository\TrendingStoryEntryListRepository;
use App\Repository\TrendingStoryFollowRepository;
use App\Service\Curation\Trending\Model\IncludedStoryModel;
use App\Service\Curation\Trending\Model\UnreadMemberModel;
use App\Service\Foundation\Text\Support\Whitespace;
use App\Service\Outbound\Mail\Digest\DigestSource\DigestSourceInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** The unread articles that joined each followed story since the last mail, whenever they were published. */
#[AsTaggedItem(priority: 20)]
final readonly class FollowedStoryDigestSource implements DigestSourceInterface
{
    public function __construct(
        private TrendingStoryFollowRepository $follows,
        private TrendingStoryEntryListRepository $members,
    ) {
    }

    public function findSections(int $userId, \DateTimeImmutable $since): array
    {
        $stories = $this->follows->findIncludedInDigestForUser($userId);
        $storyIds = array_map(static fn (IncludedStoryModel $story): int => $story->storyId, $stories);
        $unreadByStory = $this->members->findUnreadMembersByStory($userId, $storyIds);
        $sections = [];
        foreach ($stories as $story) {
            $joined = self::pickNewestJoinedSince($unreadByStory[$story->storyId] ?? [], $since);
            $entryIds = UnreadMemberModel::collectEntryIds($joined);
            if ($entryIds !== []) {
                $sections[] = new DigestSectionModel(
                    Whitespace::collapse($story->headline),
                    'trending/stories/' . $story->storyId,
                    $entryIds,
                );
            }
        }

        return $sections;
    }

    public function overviewPath(): null
    {
        return null;
    }

    /**
     * @param list<UnreadMemberModel> $members
     *
     * @return list<UnreadMemberModel> latest joined first, the newest article first among those that joined together
     */
    private static function pickNewestJoinedSince(array $members, \DateTimeImmutable $since): array
    {
        $joined = array_filter(
            $members,
            static fn (UnreadMemberModel $member): bool => $member->joinedAt > $since,
        );
        usort(
            $joined,
            static fn (UnreadMemberModel $left, UnreadMemberModel $right): int
                => [$right->joinedAt, $right->effectiveDate, $right->entryId]
                    <=> [$left->joinedAt, $left->effectiveDate, $left->entryId],
        );

        return $joined;
    }
}
