<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Service\Ingestion\Retention\EntryPruner;
use App\Service\Library\SubscriptionHistory\SubscriptionHistoryRecorder;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;
use App\Tests\Performance\Seed\SeedMarker;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final class PruneScenarioTest extends PerfTestCase
{
    public function testPrune(): void
    {
        $pruner = $this->service(EntryPruner::class);
        $entriesBefore = $this->countEntries();
        $deletedEntries = 0;

        $statements = $this->captureStatements(function () use ($pruner, &$deletedEntries): void {
            $deletedEntries = $pruner->prune();
        });

        self::assertGreaterThan(0, $deletedEntries, 'The prune scenario found nothing to prune.');
        self::assertSame($entriesBefore - $deletedEntries, $this->countEntries());
        self::assertNotSame([], $statements);
        $this->assertPlans(
            ScenarioKind::Background,
            $statements,
            new PlanPin('RetentionRepository::feedIdsOverCap', 'entry', 'idx_entry_feed_root'),
        );
    }

    public function testSubscriptionHistory(): void
    {
        $recorder = $this->service(SubscriptionHistoryRecorder::class);

        $this->assertScenario(ScenarioKind::Background, static fn () => $recorder->recordCompletedDays());
    }

    public function testPruneLeavesTheDatasetAsSeeded(): void
    {
        self::assertSame(SeedMarker::readSeededEntries($this->connection()), $this->countEntries());
    }

    private function countEntries(): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM entry');

        return is_numeric($count) ? (int) $count : throw new \LogicException('The entry count is not numeric.');
    }

    private function connection(): Connection
    {
        return $this->service(EntityManagerInterface::class)->getConnection();
    }
}
