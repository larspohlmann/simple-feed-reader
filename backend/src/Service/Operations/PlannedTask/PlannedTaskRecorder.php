<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskMissReason;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Clock\Support\ElapsedSeconds;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use App\Service\Operations\PlannedTask\Model\PlannedTaskEventModel;
use App\Service\Operations\PlannedTask\Model\StartedRunModel;

final readonly class PlannedTaskRecorder
{
    private const int FAILURE_MESSAGE_LENGTH = 500;

    public function __construct(
        private PlannedTaskRunRepository $runs,
        private NaiveUtcClock $clock,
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
        $millis = (int) round(ElapsedSeconds::between($started->startedAt, $now) * 1000);
        $verdict = $report->runVerdict();
        foreach ($this->buildEvents($started->run, $now) as $event) {
            match (true) {
                $verdict->isKeptUp() => $this->runs->saveKeptUp($event, $millis),
                $verdict === RunVerdict::OutOfTime => $this->runs->saveMiss($event, PlannedTaskMissReason::NoTimeLeft),
                default => $this->runs->saveFailure($event, null),
            };
        }
    }

    public function recordIdle(PlannedRunModel $run): void
    {
        foreach ($this->buildEvents($run, $this->clock->now()) as $event) {
            $this->runs->saveIdle($event);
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
