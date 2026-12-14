<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskMissReason;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use Symfony\Component\Clock\ClockInterface;

final readonly class PlannedTaskRecorder
{
    public function __construct(
        private PlannedTaskRunRepository $runs,
        private ClockInterface $clock,
    ) {
    }

    public function recordStarted(PlannedRunModel $run): void
    {
        $now = $this->clock->now();
        $this->recordEach($run, static fn (PlannedTaskRun $record) => $record->markStarted($run->driver, $now));
    }

    public function recordFinished(PlannedRunModel $run, VerdictReportInterface $report): void
    {
        $now = $this->clock->now();
        $verdict = $report->runVerdict();
        $this->recordEach($run, static function (PlannedTaskRun $record) use ($run, $verdict, $now): void {
            match ($verdict) {
                RunVerdict::Worked, RunVerdict::NothingDue => $record->markKeptUp($run->driver, $now),
                RunVerdict::OutOfTime => $record->markMissed($run->driver, PlannedTaskMissReason::NoTimeLeft, $now),
                RunVerdict::Failed => $record->markFailed($run->driver, 'reported failure', $now),
            };
        });
    }

    public function recordFailure(PlannedRunModel $run, \Throwable $exception): void
    {
        $now = $this->clock->now();
        $this->recordEach(
            $run,
            static fn (PlannedTaskRun $record) => $record->markFailed($run->driver, $exception->getMessage(), $now),
        );
    }

    public function recordMissed(PlannedRunModel $run, PlannedTaskMissReason $reason): void
    {
        $now = $this->clock->now();
        $this->recordEach($run, static fn (PlannedTaskRun $record) => $record->markMissed($run->driver, $reason, $now));
    }

    /** @param \Closure(): VerdictReportInterface $work */
    public function recordAround(PlannedRunModel $run, \Closure $work): VerdictReportInterface
    {
        $this->recordStarted($run);
        try {
            $report = $work();
        } catch (\Throwable $exception) {
            $this->recordFailure($run, $exception);

            throw $exception;
        }
        $this->recordFinished($run, $report);

        return $report;
    }

    /** @param \Closure(PlannedTaskRun): void $change */
    private function recordEach(PlannedRunModel $run, \Closure $change): void
    {
        foreach ($run->tasks as $task) {
            $record = $this->loadOrCreate($task, $run);
            $change($record);
            $this->runs->saveRun($record);
        }
    }

    private function loadOrCreate(PlannedTask $task, PlannedRunModel $run): PlannedTaskRun
    {
        return $this->runs->findByTask($task) ?? new PlannedTaskRun($task, $run->driver);
    }
}
