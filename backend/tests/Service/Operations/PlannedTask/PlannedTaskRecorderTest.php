<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\PlannedTaskMissReason;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use App\Service\Operations\PlannedTask\PlannedTaskRecorder;
use App\Tests\DbTestCase;
use Symfony\Component\Clock\MockClock;

final class PlannedTaskRecorderTest extends DbTestCase
{
    private MockClock $clock;
    private PlannedTaskRecorder $recorder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-14 10:00:00', 'UTC');
        $this->recorder = new PlannedTaskRecorder($this->repository(), $this->clock);
    }

    public function testAKeptUpRunSetsKeptUpAndResetsMisses(): void
    {
        $run = $this->planned(PlannedTask::Refresh);
        $this->recorder->recordMissed($run, PlannedTaskMissReason::RefreshAborted);
        $this->recorder->recordStarted($run);
        $this->clock->modify('+2 seconds');

        $this->recorder->recordFinished($run, RunVerdict::NothingDue);

        $record = $this->recordOf(PlannedTask::Refresh);
        self::assertEquals($this->clock->now(), $record->getKeptUpAt());
        self::assertSame(2000, $record->getKeptUpMillis());
        self::assertSame(0, $record->getMissesSinceKeptUp());
        self::assertEquals($this->clock->now(), $record->getFinishedAt());
    }

    public function testOutOfTimeCountsAMissAndKeepsKeptUp(): void
    {
        $run = $this->planned(PlannedTask::Refresh);
        $this->recorder->recordStarted($run);
        $this->recorder->recordFinished($run, RunVerdict::Worked);
        $keptUpAt = $this->clock->now();
        $this->clock->modify('+5 minutes');

        $this->recorder->recordFinished($run, RunVerdict::OutOfTime);

        $record = $this->recordOf(PlannedTask::Refresh);
        self::assertSame(PlannedTaskMissReason::NoTimeLeft, $record->getMissReason());
        self::assertSame(1, $record->getMissesSinceKeptUp());
        self::assertEquals($keptUpAt, $record->getKeptUpAt());
    }

    public function testAFailedVerdictRecordsAFailure(): void
    {
        $this->recorder->recordFinished($this->planned(PlannedTask::Trending), RunVerdict::Failed);

        self::assertSame('reported failure', $this->recordOf(PlannedTask::Trending)->getFailureMessage());
    }

    public function testRecordAroundRethrowsAfterRecordingTheFailure(): void
    {
        $run = $this->planned(PlannedTask::Digests);

        try {
            $this->recorder->recordAround($run, static fn (): never => throw new \RuntimeException('it broke'));
            self::fail('The exception must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('it broke', $exception->getMessage());
        }

        $record = $this->recordOf(PlannedTask::Digests);
        self::assertSame('it broke', $record->getFailureMessage());
        self::assertEquals($this->clock->now(), $record->getFailedAt());
        self::assertNotNull($record->getFinishedAt());
    }

    public function testRecordAroundReturnsTheReportAndRecordsKeepingUp(): void
    {
        $report = $this->recorder->recordAround(
            $this->planned(PlannedTask::Digests),
            static fn (): RunVerdict => RunVerdict::Worked,
        );

        self::assertSame(RunVerdict::Worked, $report);
        self::assertNotNull($this->recordOf(PlannedTask::Digests)->getKeptUpAt());
    }

    public function testALongFailureMessageIsTruncated(): void
    {
        $this->recorder->recordFailure(
            $this->planned(PlannedTask::Digests),
            new \RuntimeException(str_repeat('x', 600)),
        );

        self::assertSame(500, mb_strlen((string) $this->recordOf(PlannedTask::Digests)->getFailureMessage()));
    }

    public function testOneRunRecordsEveryTaskItNames(): void
    {
        $this->recorder->recordFinished(
            $this->planned(PlannedTask::LinkCards, PlannedTask::Transcripts),
            RunVerdict::Worked,
        );

        self::assertSame(['link_cards', 'transcripts'], $this->sortedKeys());
    }

    public function testTheDriverIsTheLastAttempts(): void
    {
        $this->recorder->recordFinished($this->planned(PlannedTask::Refresh), RunVerdict::Worked);
        $this->recorder->recordFinished(
            new PlannedRunModel(PlannedTaskDriver::Tick, [PlannedTask::Refresh]),
            RunVerdict::Worked,
        );

        self::assertSame(PlannedTaskDriver::Tick, $this->recordOf(PlannedTask::Refresh)->getDriver());
    }

    private function planned(PlannedTask ...$tasks): PlannedRunModel
    {
        return new PlannedRunModel(PlannedTaskDriver::Scheduler, array_values($tasks));
    }

    private function recordOf(PlannedTask $task): PlannedTaskRun
    {
        $this->entityManager->clear();

        return $this->repository()->findAllByTask()[$task->value];
    }

    /** @return list<string> */
    private function sortedKeys(): array
    {
        $keys = array_keys($this->repository()->findAllByTask());
        sort($keys);

        return $keys;
    }

    private function repository(): PlannedTaskRunRepository
    {
        $repository = $this->entityManager->getRepository(PlannedTaskRun::class);
        self::assertInstanceOf(PlannedTaskRunRepository::class, $repository);

        return $repository;
    }
}
