<?php

declare(strict_types=1);

namespace App\Service\Foundation\FeatureUse;

use App\Enum\PlannedTask;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('app.feature_use')]
interface FeatureUseInterface
{
    /** @return non-empty-list<PlannedTask> */
    public function plannedTasks(): array;

    public function isInUse(): bool;
}
