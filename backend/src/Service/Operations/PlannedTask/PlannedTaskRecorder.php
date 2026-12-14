<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskMissReason;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use App\Service\Operations\PlannedTask\Model\PlannedTaskEventModel;
use App\Service\Operations\PlannedTask\Model\StartedRunModel;
use Symfony\Component\Clock\ClockInterface;

final readonly class PlannedTaskRecorder
{
    private const int FAILURE_MESSAGE_LENGTH = 500;

    public function __construct(
        private PlannedTaskRunRepository $runs,
        private ClockInterface $clock,
    ) {
    }

    public function recordStarted(PlannedRunModel $run): StartedRunModel
    {
        $started = new StartedRunModel($run, $this->clock->now());
        foreach ($this->buildEvents($run, $started->startedAt) as $event) {
            $this->runs->saveStarted($event);
        }

        return $started;
    }

    public function recordFinished(StartedRunModel $started, VerdictReportInterface $report): void
    {
        $now = $this->clock->now();
        $millis = (int) round(((float) $now->format('U.u') - (float) $started->startedAt->format('U.u')) * 1000);
        $verdict = $report->runVerdict();
        foreach ($this->buildEvents($started->run, $now) as $event) {
            match ($verdict) {
                RunVerdict::Worked, RunVerdict::NothingDue => $this->runs->saveKeptUp($event, $millis),
                RunVerdict::OutOfTime => $this->runs->saveMiss($event, PlannedTaskMissReason::NoTimeLeft),
                RunVerdict::Failed => $this->runs->saveFailure($event, 'reported failure'),
            };
        }
    }

    public function recordFailure(StartedRunModel $started, \Throwable $exception): void
    {
        foreach ($this->buildEvents($started->run, $this->clock->now()) as $event) {
            $this->runs->saveFailure($event, $this->truncateMessage($exception->getMessage()));
        }
    }

    public function recordMissed(PlannedRunModel $run, PlannedTaskMissReason $reason): void
    {
        foreach ($this->buildEvents($run, $this->clock->now()) as $event) {
            $this->runs->saveMiss($event, $reason);
        }
    }

    /**
     * @template TReport of VerdictReportInterface
     *
     * @param \Closure(): TReport $work
     *
     * @return TReport
     */
    public function recordAround(PlannedRunModel $run, \Closure $work): VerdictReportInterface
    {
        $started = $this->recordStarted($run);
        try {
            $report = $work();
        } catch (\Throwable $exception) {
            $this->recordFailure($started, $exception);

            throw $exception;
        }
        $this->recordFinished($started, $report);

        return $report;
    }

    /** @return list<PlannedTaskEventModel> */
    private function buildEvents(PlannedRunModel $run, \DateTimeImmutable $at): array
    {
        return array_map(
            static fn (PlannedTask $task): PlannedTaskEventModel => new PlannedTaskEventModel($task, $run->driver, $at),
            $run->tasks,
        );
    }

    private function truncateMessage(string $message): string
    {
        return mb_substr(mb_scrub($message), 0, self::FAILURE_MESSAGE_LENGTH);
    }
}
