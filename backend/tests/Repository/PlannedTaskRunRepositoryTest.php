<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\PlannedTaskMissReason;
use App\Repository\PlannedTaskRunRepository;
use App\Tests\DbTestCase;

final class PlannedTaskRunRepositoryTest extends DbTestCase
{
    public function testARunRoundTrips(): void
    {
        $started = new \DateTimeImmutable('2026-12-14 10:00:00');
        $run = new PlannedTaskRun(PlannedTask::LinkCards, PlannedTaskDriver::Scheduler);
        $run->markStarted(PlannedTaskDriver::Scheduler, $started);
        $run->markMissed(PlannedTaskDriver::Tick, PlannedTaskMissReason::NoTimeLeft, $started->modify('+5 seconds'));
        $run->markFailed(PlannedTaskDriver::Tick, 'boom', $started->modify('+6 seconds'));
        $this->repository()->saveRun($run);
        $this->entityManager->clear();

        $loaded = $this->repository()->findAllByTask()['link_cards'];

        self::assertSame(PlannedTaskDriver::Tick, $loaded->getDriver());
        self::assertEquals($started, $loaded->getStartedAt());
        self::assertSame(PlannedTaskMissReason::NoTimeLeft, $loaded->getMissReason());
        self::assertSame(1, $loaded->getMissesSinceKeptUp());
        self::assertSame('boom', $loaded->getFailureMessage());
        self::assertNull($loaded->getKeptUpAt());
        self::assertNull($loaded->getKeptUpMillis());
    }

    private function repository(): PlannedTaskRunRepository
    {
        $repository = $this->entityManager->getRepository(PlannedTaskRun::class);
        self::assertInstanceOf(PlannedTaskRunRepository::class, $repository);

        return $repository;
    }
}
