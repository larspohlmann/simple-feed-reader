<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Library\ListCache\ListCacheUpkeep;
use App\Service\Operations\Maintenance\Model\ListPagesSweepReportModel;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** After every sweep that writes the tables the list pages show; only the image clean-up and the books, which write none, follow. */
#[AsTaggedItem(index: 'listPages', priority: 1)]
final readonly class ListPagesTickSweep implements MaintenanceSweepInterface
{
    public function __construct(
        private ListCacheUpkeep $upkeep,
    ) {
    }

    public function run(\DateTimeImmutable $deadline): ListPagesSweepReportModel
    {
        $tick = $this->upkeep->runTick($deadline);

        return new ListPagesSweepReportModel(
            $tick->rebuild->rebuiltUsers,
            $tick->rebuild->deferredUsers,
            $tick->prunedChanges,
        );
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::ListPages];
    }

    public function idleReport(): ListPagesSweepReportModel
    {
        return ListPagesSweepReportModel::none();
    }
}
