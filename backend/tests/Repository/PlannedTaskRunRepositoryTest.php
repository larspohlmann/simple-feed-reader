<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\PlannedTaskMissReason;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Operations\PlannedTask\Model\PlannedTaskEventModel;
use App\Tests\DbTestCase;

final class PlannedTaskRunRepositoryTest extends DbTestCase
{
    public function testARunRoundTrips(): void
    {
        $at = new \DateTimeImmutable('2026-12-14 10:00:00');
        $this->repository()->saveStarted($this->event($at));
        $this->repository()->saveMiss($this->event($at->modify('+5 seconds')), PlannedTaskMissReason::NoTimeLeft);
        $this->repository()->saveFailure($this->event($at->modify('+6 seconds')), 'boom');

        $loaded = $this->repository()->findAllByTask()['link_cards'];

        self::assertSame(PlannedTaskDriver::Tick, $loaded->getDriver());
        self::assertEquals($at, $loaded->getStartedAt());
        self::assertSame(PlannedTaskMissReason::NoTimeLeft, $loaded->getMissReason());
        self::assertSame(1, $loaded->getMissesSinceKeptUp());
        self::assertSame('boom', $loaded->getFailureMessage());
        self::assertNull($loaded->getKeptUpAt());
        self::assertNull($loaded->getKeptUpMillis());
    }

    public function testTwoUpsertsForANewTaskBothSucceedAndCountTheMisses(): void
    {
        $at = new \DateTimeImmutable('2026-12-14 10:00:00');

        $this->repository()->saveMiss($this->event($at), PlannedTaskMissReason::NoTimeLeft);
        $this->repository()->saveMiss($this->event($at), PlannedTaskMissReason::NoTimeLeft);

        self::assertSame(2, $this->repository()->findAllByTask()['link_cards']->getMissesSinceKeptUp());
    }

    public function testAKeptUpUpsertResetsTheMisses(): void
    {
        $at = new \DateTimeImmutable('2026-12-14 10:00:00');
        $this->repository()->saveMiss($this->event($at), PlannedTaskMissReason::NoTimeLeft);

        $this->repository()->saveKeptUp($this->event($at), 1500);

        $this->entityManager->clear();
        $loaded = $this->repository()->findAllByTask()['link_cards'];
        self::assertSame(0, $loaded->getMissesSinceKeptUp());
        self::assertSame(1500, $loaded->getKeptUpMillis());
    }

    public function testAnIdleUpsertIsAFinishedKeptUpRunThatResetsTheMisses(): void
    {
        $at = new \DateTimeImmutable('2026-12-14 10:00:00');
        $this->repository()->saveKeptUp($this->event($at), 1500);
        $this->repository()->saveMiss($this->event($at->modify('+5 seconds')), PlannedTaskMissReason::NoTimeLeft);

        $this->repository()->saveIdle($this->event($at->modify('+10 seconds')));

        $this->entityManager->clear();
        $loaded = $this->repository()->findAllByTask()['link_cards'];
        self::assertEquals($at->modify('+10 seconds'), $loaded->getStartedAt());
        self::assertEquals($at->modify('+10 seconds'), $loaded->getKeptUpAt());
        self::assertEquals($at->modify('+10 seconds'), $loaded->getFinishedAt());
        self::assertFalse($loaded->isUnfinished());
        self::assertSame(0, $loaded->getKeptUpMillis());
        self::assertSame(0, $loaded->getMissesSinceKeptUp());
    }

    public function testAFailureWithoutAMessageClearsTheEarlierMessage(): void
    {
        $at = new \DateTimeImmutable('2026-12-14 10:00:00');
        $this->repository()->saveFailure($this->event($at), 'boom');

        $this->repository()->saveFailure($this->event($at->modify('+5 seconds')), null);

        $this->entityManager->clear();
        $loaded = $this->repository()->findAllByTask()['link_cards'];
        self::assertEquals($at->modify('+5 seconds'), $loaded->getFailedAt());
        self::assertNull($loaded->getFailureMessage());
    }

    /** An older release writes the name it knows while a deploy is under way (#3219). */
    public function testARowOfATaskThatIsGoneIsLeftOut(): void
    {
        $this->repository()->saveIdle($this->event(new \DateTimeImmutable('2026-12-14 10:00:00')));
        $this->entityManager->getConnection()->insert(
            'planned_task_run',
            ['task' => 'muted_terms', 'driver' => PlannedTaskDriver::Tick->value],
        );

        self::assertSame(['link_cards'], array_keys($this->repository()->findAllByTask()));
    }

    private function event(\DateTimeImmutable $at): PlannedTaskEventModel
    {
        return new PlannedTaskEventModel(PlannedTask::LinkCards, PlannedTaskDriver::Tick, $at);
    }

    private function repository(): PlannedTaskRunRepository
    {
        $repository = $this->entityManager->getRepository(PlannedTaskRun::class);
        self::assertInstanceOf(PlannedTaskRunRepository::class, $repository);

        return $repository;
    }
}
