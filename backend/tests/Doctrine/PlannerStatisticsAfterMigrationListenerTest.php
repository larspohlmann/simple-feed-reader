<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Tests\DbTestCase;
use App\Tests\Support\PlannerProbeTable;
use Doctrine\Migrations\Event\MigrationsEventArgs;
use Doctrine\Migrations\Events;
use Doctrine\Migrations\Metadata\MigrationPlanList;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;

final class PlannerStatisticsAfterMigrationListenerTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessSqlite();
        PlannerProbeTable::createAnalyzedAtTwoRowsThenFilled($this->entityManager->getConnection());
    }

    public function testAMigrateRunRefreshesThePlannerStatistics(): void
    {
        $this->dispatchMigrated(new MigratorConfiguration());

        self::assertSame(['102 15'], PlannerProbeTable::readStatistics($this->entityManager->getConnection()));
    }

    public function testADryRunLeavesThemAlone(): void
    {
        $this->dispatchMigrated(new MigratorConfiguration()->setDryRun(true));

        self::assertSame(['2 1'], PlannerProbeTable::readStatistics($this->entityManager->getConnection()));
    }

    private function dispatchMigrated(MigratorConfiguration $configuration): void
    {
        $this->entityManager->getEventManager()->dispatchEvent(
            Events::onMigrationsMigrated,
            new MigrationsEventArgs(
                $this->entityManager->getConnection(),
                new MigrationPlanList([], Direction::UP),
                $configuration,
            ),
        );
    }
}
