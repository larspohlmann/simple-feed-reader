<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Library\EpubExport\EpubExportSweep;
use App\Service\Library\EpubExport\Model\EpubExportSweepReportModel;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'epubExports', priority: 55)]
final readonly class EpubExportsTickSweep implements MaintenanceSweepInterface
{
    public function __construct(private EpubExportSweep $epubExportSweep)
    {
    }

    public function run(\DateTimeImmutable $deadline): EpubExportSweepReportModel
    {
        return $this->epubExportSweep->sweep($deadline);
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::EpubExports];
    }

    public function idleReport(): EpubExportSweepReportModel
    {
        return EpubExportSweepReportModel::none();
    }
}
