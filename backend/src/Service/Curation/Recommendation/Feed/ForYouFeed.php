<?php

declare(strict_types=1);

namespace App\Service\Curation\Recommendation\Feed;

use App\Repository\EntryListRow;
use App\Repository\ForYouFeedQuery;
use App\Repository\RecommendationFeedRow;
use App\Service\Curation\Recommendation\Feed\Model\FeedAnnotationVisibilityModel;
use App\Service\Curation\Recommendation\Feed\Model\ForYouFeedPageModel;
use App\Service\Curation\Recommendation\Settings\RecommendationSettingsResolver;
use App\Service\Library\EntryList\EntryListRowEnricher;

/**
 * A page of the user's for-you feed, enriched like every entry list, annotated as the reader's "show score and
 * reasons" allows.
 */
final readonly class ForYouFeed
{
    public function __construct(
        private RecommendationFeedPager $pager,
        private RecommendationSettingsResolver $settings,
        private EntryListRowEnricher $enricher,
    ) {
    }

    public function page(ForYouFeedQuery $query): ForYouFeedPageModel
    {
        $page = $this->pager->page($query);

        $visibility = new FeedAnnotationVisibilityModel(
            showScoreAndReasons: $this->settings->forUser($query->user)->showScoreAndReasons,
        );

        return new ForYouFeedPageModel(
            $this->enrichedRows($page->rows, $query->userId()),
            $page->nextCursor,
            $visibility,
        );
    }

    /**
     * @param list<RecommendationFeedRow> $rows
     *
     * @return list<RecommendationFeedRow>
     */
    private function enrichedRows(array $rows, int $userId): array
    {
        $entryRows = $this->enricher->enrichContent(
            array_map(static fn (RecommendationFeedRow $row): EntryListRow => $row->row, $rows),
            $userId,
        );

        return array_map(
            static fn (RecommendationFeedRow $row, EntryListRow $entryRow) => $row->withRow($entryRow),
            $rows,
            $entryRows,
        );
    }
}
