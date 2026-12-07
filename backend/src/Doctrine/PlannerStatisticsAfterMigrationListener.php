<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Repository\PlannerStatisticsRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Migrations\Event\MigrationsEventArgs;
use Doctrine\Migrations\Events;

/** Statistics are otherwise refreshed daily, so an index a migration added would be planned without any until then. */
#[AsDoctrineListener(event: Events::onMigrationsMigrated)]
final readonly class PlannerStatisticsAfterMigrationListener
{
    public function __construct(private PlannerStatisticsRepository $plannerStatistics)
    {
    }

    public function onMigrationsMigrated(MigrationsEventArgs $event): void
    {
        if ($event->getMigratorConfiguration()->isDryRun()) {
            return;
        }

        $this->plannerStatistics->refresh();
    }
}
