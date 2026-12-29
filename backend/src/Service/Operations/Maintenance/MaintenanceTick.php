<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\PlannedTaskMissReason;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Ingestion\Refresh\RefreshCatchUp;
use App\Service\Operations\Logging\Loki\LokiSpoolShipper;
use App\Service\Operations\Maintenance\MaintenanceSweep\MaintenanceSweepInterface;
use App\Service\Operations\Maintenance\Model\MaintenanceSweepsModel;
use App\Service\Operations\Maintenance\Model\MaintenanceTickReportModel;
use App\Service\Operations\Maintenance\Model\MaintenanceTickWorkModel;
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Service\Operations\PlannedTask\PlannedTaskRecorder;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Refresh first (further passes only while a whole one fits in the window's first half), sweeps next, log spool last,
 * even on a throw. A refresh that aborted on a persistence failure skips that tick's sweeps: the database just failed,
 * so they wait for the next one. A sweep that closes the manager has it reset before the next one runs.
 */
final readonly class MaintenanceTick
{
    public const int REFRESH_BUDGET_SECONDS = 20;

    /** @param iterable<string, MaintenanceSweepInterface> $sweeps */
    public function __construct(
        private RefreshCatchUp $refreshCatchUp,
        #[AutowireIterator('app.maintenance_sweep', indexAttribute: 'index')]
        private iterable $sweeps,
        private LokiSpoolShipper $logSpoolShipper,
        private ClockInterface $clock,
        private ManagerReopener $managerReopener,
        private PlannedTaskRecorder $plannedTaskRecorder,
        private PlannedTaskActivity $plannedTaskActivity,
        private int $tickWindowSeconds,
    ) {
    }

    public function run(): MaintenanceTickReportModel
    {
        try {
            $work = $this->plannedTaskRecorder->recordAround(
                $this->tickRun(PlannedTask::MaintenanceTick),
                fn (): MaintenanceTickWorkModel => $this->runTick(),
            );
        } finally {
            $logShipping = $this->logSpoolShipper->ship();
        }

        return new MaintenanceTickReportModel($work->refresh, $work->sweeps, $logShipping);
    }

    private function runTick(): MaintenanceTickWorkModel
    {
        $startedAt = $this->clock->now();
        $deadline = $startedAt->modify(\sprintf('+%d seconds', $this->tickWindowSeconds));
        $refreshDeadline = $startedAt->modify(\sprintf('+%d seconds', intdiv($this->tickWindowSeconds, 2)));
        $refresh = $this->plannedTaskRecorder->recordAround(
            $this->tickRun(PlannedTask::Refresh),
            fn (): RefreshReportModel => $this->refreshCatchUp->runUntil(
                $refreshDeadline,
                self::REFRESH_BUDGET_SECONDS,
            ),
        );
        $this->managerReopener->ensureManagerOpen();
        $inactiveTasks = $this->plannedTaskActivity->findInactiveTasks();
        $sweeps = $refresh->isAborted()
            ? $this->skippedSweeps($inactiveTasks)
            : $this->sweep($deadline, $inactiveTasks);

        return new MaintenanceTickWorkModel($refresh, $sweeps);
    }

    /** @param list<PlannedTask> $inactiveTasks */
    private function sweep(\DateTimeImmutable $deadline, array $inactiveTasks): MaintenanceSweepsModel
    {
        $reports = [];
        foreach ($this->sweeps as $name => $sweep) {
            $this->managerReopener->ensureManagerOpen();
            [$activeTasks, $idleTasks] = $this->splitByActivity($sweep, $inactiveTasks);
            if ([] !== $idleTasks) {
                $this->plannedTaskRecorder->recordIdle($this->tickRun(...$idleTasks));
            }
            if ([] === $activeTasks) {
                $reports[$name] = $sweep->idleReport();

                continue;
            }

            $reports[$name] = $this->plannedTaskRecorder->recordAround(
                $this->tickRun(...$activeTasks),
                static fn (): VerdictReportInterface => $sweep->run($deadline),
            );
        }

        return MaintenanceSweepsModel::ran($reports);
    }

    /** @param list<PlannedTask> $inactiveTasks */
    private function skippedSweeps(array $inactiveTasks): MaintenanceSweepsModel
    {
        $reports = [];
        foreach ($this->sweeps as $name => $sweep) {
            [$activeTasks] = $this->splitByActivity($sweep, $inactiveTasks);
            if ([] !== $activeTasks) {
                $this->plannedTaskRecorder->recordMissed(
                    $this->tickRun(...$activeTasks),
                    PlannedTaskMissReason::RefreshAborted,
                );
            }
            $reports[$name] = $sweep->idleReport();
        }

        return MaintenanceSweepsModel::skippedAfterAbortedRefresh($reports);
    }

    /**
     * @param list<PlannedTask> $inactiveTasks
     *
     * @return array{list<PlannedTask>, list<PlannedTask>}
     */
    private function splitByActivity(MaintenanceSweepInterface $sweep, array $inactiveTasks): array
    {
        $activeTasks = [];
        $idleTasks = [];
        foreach ($sweep->plannedTasks() as $task) {
            if (in_array($task, $inactiveTasks, true)) {
                $idleTasks[] = $task;

                continue;
            }
            $activeTasks[] = $task;
        }

        return [$activeTasks, $idleTasks];
    }

    private function tickRun(PlannedTask ...$tasks): PlannedRunModel
    {
        return new PlannedRunModel(PlannedTaskDriver::Tick, array_values($tasks));
    }
}
