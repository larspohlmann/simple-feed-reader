<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard;

use App\Repository\ShareEnrichmentRepository;
use App\Service\Content\LinkCard\Model\LinkCardBudgetModel;
use App\Service\Content\LinkCard\Model\LinkCardSweepReportModel;
use App\Service\Foundation\Clock\NaiveUtcClock;

final readonly class LinkCardSweep
{
    public function __construct(
        private ShareEnrichmentRepository $enrichments,
        private ShareLinkCards $shareLinkCards,
        private NaiveUtcClock $clock,
    ) {
    }

    public function sweep(LinkCardBudgetModel $budget): LinkCardSweepReportModel
    {
        if ($budget->isEmpty()) {
            return $this->enrichments->hasClaimableLinkCards($this->clock->now())
                ? LinkCardSweepReportModel::outOfTime()
                : LinkCardSweepReportModel::none();
        }

        $queued = $this->enrichments->findClaimableLinkCards($this->clock->now(), $budget->fetches);

        return new LinkCardSweepReportModel(\count($queued), $this->shareLinkCards->complete($queued, $budget));
    }
}
