<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\MutedTermRepository;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class MutedTermsInUse implements FeatureUseInterface
{
    public function __construct(private MutedTermRepository $mutedTerms)
    {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::MutedTerms];
    }

    public function isInUse(): bool
    {
        return $this->mutedTerms->hasBackfilling();
    }
}
