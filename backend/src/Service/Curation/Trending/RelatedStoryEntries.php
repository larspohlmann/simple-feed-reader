<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Repository\EntryListPage;
use App\Repository\RelatedStoryEntryListRepository;
use App\Repository\RelatedStoryExclusion;
use App\Repository\RelatedStoryListQuery;
use App\Service\Curation\Trending\Model\RelatedStoryEntriesModel;
use App\Service\Foundation\Url\UrlNormalizer;

/** Lists the other articles of every story of the reader's that holds an article or a link, hidden stories included. */
final readonly class RelatedStoryEntries
{
    public function __construct(
        private RelatedStoryEntryListRepository $related,
        private UrlNormalizer $urlNormalizer,
    ) {
    }

    public function listForEntry(int $userId, int $entryId, EntryListPage $page): RelatedStoryEntriesModel
    {
        $storyIds = $this->related->findStoryIdsOfEntry($userId, $entryId);
        if ($storyIds === []) {
            return RelatedStoryEntriesModel::none();
        }

        return $this->list(
            new RelatedStoryListQuery($userId, $storyIds, $this->related->readEntryExclusion($entryId), $page),
        );
    }

    public function listForLink(int $userId, string $url, EntryListPage $page): RelatedStoryEntriesModel
    {
        $urlHash = $this->urlNormalizer->hash($url);
        if ($urlHash === null) {
            return RelatedStoryEntriesModel::none();
        }
        $storyIds = $this->related->findStoryIdsOfLink($userId, $urlHash);
        if ($storyIds === []) {
            return RelatedStoryEntriesModel::none();
        }

        return $this->list(
            new RelatedStoryListQuery($userId, $storyIds, $this->related->readLinkExclusion($urlHash), $page),
        );
    }

    private function list(RelatedStoryListQuery $query): RelatedStoryEntriesModel
    {
        return new RelatedStoryEntriesModel($this->related->listMembers($query), $this->related->countMembers($query));
    }
}
