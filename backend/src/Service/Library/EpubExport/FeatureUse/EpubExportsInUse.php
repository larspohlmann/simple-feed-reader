<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\EpubExportRepository;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class EpubExportsInUse implements FeatureUseInterface
{
    public function __construct(private EpubExportRepository $exports)
    {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::EpubExports];
    }

    public function isInUse(): bool
    {
        return $this->exports->hasAny();
    }
}
