<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Entity\InstanceSetting;
use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\PlannedTaskMissReason;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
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
        $this->recorder = new PlannedTaskRecorder($this->repository(), new NaiveUtcClock($this->clock));
    }

    public function testAKeptUpRunSetsKeptUpAndResetsMisses(): void
    {
        $run = $this->planned(PlannedTask::Refresh);
        $this->recorder->recordMissed($run, PlannedTaskMissReason::RefreshAborted);
        $started = $this->recorder->recordStarted($run);
        $this->entityManager->clear();
        $this->clock->modify('+2 seconds');

        $this->recorder->recordFinished($started, RunVerdict::NothingDue);

        $record = $this->recordOf(PlannedTask::Refresh);
        self::assertEquals($this->clock->now(), $record->getKeptUpAt());
        self::assertSame(2000, $record->getKeptUpMillis());
        self::assertSame(0, $record->getMissesSinceKeptUp());
        self::assertEquals($this->clock->now(), $record->getFinishedAt());
    }

    public function testOutOfTimeCountsAMissAndKeepsKeptUp(): void
    {
        $run = $this->planned(PlannedTask::Refresh);
        $this->recorder->recordFinished($this->recorder->recordStarted($run), RunVerdict::Worked);
        $keptUpAt = $this->clock->now();
        $this->clock->modify('+5 minutes');

        $this->recorder->recordFinished($this->recorder->recordStarted($run), RunVerdict::OutOfTime);

        $record = $this->recordOf(PlannedTask::Refresh);
        self::assertSame(PlannedTaskMissReason::NoTimeLeft, $record->getMissReason());
        self::assertSame(1, $record->getMissesSinceKeptUp());
        self::assertEquals($keptUpAt, $record->getKeptUpAt());
    }

    public function testAFailedVerdictRecordsAFailureWithoutAMessage(): void
    {
        $run = $this->planned(PlannedTask::Trending);
        $this->recorder->recordFailure($this->recorder->recordStarted($run), new \RuntimeException('an earlier break'));

        $this->recorder->recordFinished($this->recorder->recordStarted($run), RunVerdict::Failed);

        $record = $this->recordOf(PlannedTask::Trending);
        self::assertEquals($this->clock->now(), $record->getFailedAt());
        self::assertNull($record->getFailureMessage());
    }

    public function testRecordAroundRethrowsAfterRecordingTheFailure(): void
    {
        $run = $this->planned(PlannedTask::Digests);

        try {
            $this->recorder->recordAround($run, static fn (): RunVerdict => self::breakWith('it broke'));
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
        $started = $this->recorder->recordStarted($this->planned(PlannedTask::Digests));
        $this->recorder->recordFailure($started, new \RuntimeException(str_repeat('ü', 600)));

        $message = (string) $this->recordOf(PlannedTask::Digests)->getFailureMessage();
        self::assertSame(500, mb_strlen($message));
        self::assertTrue(mb_check_encoding($message, 'UTF-8'));
    }

    public function testOneRunRecordsEveryTaskItNames(): void
    {
        $started = $this->recorder->recordStarted($this->planned(PlannedTask::LinkCards, PlannedTask::Transcripts));
        $this->recorder->recordFinished($started, RunVerdict::Worked);

        self::assertSame(['link_cards', 'transcripts'], $this->sortedKeys());
    }

    public function testTheDriverIsTheLastAttempts(): void
    {
        $this->recorder->recordMissed($this->planned(PlannedTask::Refresh), PlannedTaskMissReason::NoTimeLeft);
        $this->recorder->recordMissed(
            new PlannedRunModel(PlannedTaskDriver::Tick, [PlannedTask::Refresh]),
            PlannedTaskMissReason::NoTimeLeft,
        );

        self::assertSame(PlannedTaskDriver::Tick, $this->recordOf(PlannedTask::Refresh)->getDriver());
    }

    public function testAFailureIsRecordedAndRethrownAfterTheWorkClosedTheEntityManager(): void
    {
        $run = $this->planned(PlannedTask::Digests);

        try {
            $this->recorder->recordAround($run, function (): RunVerdict {
                $this->entityManager->close();

                return self::breakWith('broken after close');
            });
            self::fail('The exception must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('broken after close', $exception->getMessage());
        }

        $failure = $this->entityManager->getConnection()->fetchOne(
            'SELECT failure_message FROM planned_task_run WHERE task = ?',
            ['digests'],
        );
        self::assertSame('broken after close', $failure);
    }

    public function testRecordingPersistsNoPendingEntityChange(): void
    {
        $this->entityManager->persist(new InstanceSetting());

        $this->recorder->recordFinished(
            $this->recorder->recordStarted($this->planned(PlannedTask::Digests)),
            RunVerdict::Worked,
        );

        $settingRows = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM instance_setting');
        self::assertEquals(0, $settingRows);
    }

    private static function breakWith(string $message): RunVerdict
    {
        throw new \RuntimeException($message);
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
