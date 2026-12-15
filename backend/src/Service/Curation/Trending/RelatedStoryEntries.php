<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Entity\User;
use App\Repository\EntryListPage;
use App\Repository\ReadingSettingsRepository;
use App\Repository\RelatedStoryEntryListRepository;
use App\Repository\RelatedStoryListQuery;
use App\Service\Curation\Trending\Model\RelatedStoryEntriesModel;
use App\Service\Foundation\Url\UrlNormalizer;

/** Lists the other articles of every story of the reader's that holds an article or a link, hidden stories included. */
final readonly class RelatedStoryEntries
{
    public function __construct(
        private RelatedStoryEntryListRepository $related,
        private UrlNormalizer $urlNormalizer,
        private ReadingSettingsRepository $readingSettings,
    ) {
    }

    public function listForEntry(User $user, int $entryId, EntryListPage $page): RelatedStoryEntriesModel
    {
        if (!$this->isTrendingEnabled($user)) {
            return RelatedStoryEntriesModel::none();
        }
        $userId = $user->requireId();
        $storyIds = $this->related->findEntryStoryIds($userId, $entryId);
        if ($storyIds === []) {
            return RelatedStoryEntriesModel::none();
        }

        return $this->list(
            new RelatedStoryListQuery($userId, $storyIds, $this->related->readEntryExclusion($entryId), $page),
        );
    }

    public function listForLink(User $user, string $url, EntryListPage $page): RelatedStoryEntriesModel
    {
        $urlHash = $this->urlNormalizer->hash($url);
        if ($urlHash === null || !$this->isTrendingEnabled($user)) {
            return RelatedStoryEntriesModel::none();
        }
        $userId = $user->requireId();
        $storyIds = $this->related->findLinkStoryIds($userId, $urlHash);
        if ($storyIds === []) {
            return RelatedStoryEntriesModel::none();
        }

        return $this->list(
            new RelatedStoryListQuery($userId, $storyIds, $this->related->readLinkExclusion($urlHash), $page),
        );
    }

    private function isTrendingEnabled(User $user): bool
    {
        return $this->readingSettings->forUser($user)->isTrendingEnabled();
    }

    private function list(RelatedStoryListQuery $query): RelatedStoryEntriesModel
    {
        return new RelatedStoryEntriesModel(
            $this->related->listMembers($query),
            $this->related->countMembers($query),
            $this->related->findLatestJoinedStory($query->userId, $query->storyIds),
        );
    }
}
