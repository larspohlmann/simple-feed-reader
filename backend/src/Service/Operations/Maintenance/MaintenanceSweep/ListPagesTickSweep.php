<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Service\Library\ListCache\ListCacheUpkeep;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Operations\Maintenance\Model\ListPagesSweepReportModel;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** Last, because the sweeps before it write the tables the list pages show. */
#[AsTaggedItem(index: 'listPages', priority: 1)]
final readonly class ListPagesTickSweep implements MaintenanceSweepInterface
{
    public function __construct(
        private ListPageRebuilder $rebuilder,
        private ListCacheUpkeep $upkeep,
    ) {
    }

    public function run(\DateTimeImmutable $deadline): ListPagesSweepReportModel
    {
        $prunedChanges = $this->upkeep->pruneChangeLog();
        $rebuild = $this->rebuilder->rebuildDirty($deadline);
        $this->upkeep->prunePoolOnceADayBefore($deadline);

        return new ListPagesSweepReportModel($rebuild->rebuiltUsers, $rebuild->deferredUsers, $prunedChanges);
    }

    public function idleReport(): ListPagesSweepReportModel
    {
        return ListPagesSweepReportModel::none();
    }
}
