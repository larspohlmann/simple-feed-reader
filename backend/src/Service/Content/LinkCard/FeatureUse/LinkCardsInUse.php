<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\ShareEnrichmentRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class LinkCardsInUse implements FeatureUseInterface
{
    public function __construct(
        private ShareEnrichmentRepository $enrichments,
        private NaiveUtcClock $clock,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::LinkCards];
    }

    public function isInUse(): bool
    {
        return $this->enrichments->hasClaimableLinkCards($this->clock->now());
    }
}
