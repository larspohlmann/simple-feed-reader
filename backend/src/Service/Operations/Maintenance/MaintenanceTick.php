<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\PlannedTaskMissReason;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Ingestion\Refresh\Model\RefreshRequestModel;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunner;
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
 * Refresh first, then the sweeps; the log spool ships last, even when the work or its recording throws. A refresh
 * that aborted on a persistence failure skips the sweeps that tick: the database just failed, so they wait for the
 * next one. A sweep that closes the manager has it reset before the next one runs.
 */
final readonly class MaintenanceTick
{
    public const int REFRESH_BUDGET_SECONDS = 20;

    /** @param iterable<string, MaintenanceSweepInterface> $sweeps */
    public function __construct(
        private RefreshRunner $refreshRunner,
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
        $deadline = $this->clock->now()->modify(\sprintf('+%d seconds', $this->tickWindowSeconds));
        $refresh = $this->plannedTaskRecorder->recordAround(
            $this->tickRun(PlannedTask::Refresh),
            fn (): RefreshReportModel => $this->refreshRunner->run(
                RefreshRequestModel::allDue(self::REFRESH_BUDGET_SECONDS),
            ),
        );
        $sweeps = $refresh->isAborted() ? $this->skippedSweeps() : $this->sweep($deadline);

        return new MaintenanceTickWorkModel($refresh, $sweeps);
    }

    private function sweep(\DateTimeImmutable $deadline): MaintenanceSweepsModel
    {
        $reports = [];
        foreach ($this->sweeps as $name => $sweep) {
            $this->managerReopener->ensureManagerOpen();
            $activeTasks = $this->findActiveTasks($sweep);
            $this->recordIdleTasks($sweep, $activeTasks);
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

    private function skippedSweeps(): MaintenanceSweepsModel
    {
        $reports = [];
        foreach ($this->sweeps as $name => $sweep) {
            $activeTasks = $this->findActiveTasks($sweep);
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

    /** @return list<PlannedTask> */
    private function findActiveTasks(MaintenanceSweepInterface $sweep): array
    {
        return array_values(array_filter(
            $sweep->plannedTasks(),
            fn (PlannedTask $task): bool => $this->plannedTaskActivity->isActive($task),
        ));
    }

    /** @param list<PlannedTask> $activeTasks */
    private function recordIdleTasks(MaintenanceSweepInterface $sweep, array $activeTasks): void
    {
        $idleTasks = array_filter(
            $sweep->plannedTasks(),
            static fn (PlannedTask $task): bool => !in_array($task, $activeTasks, true),
        );
        if ([] !== $idleTasks) {
            $this->plannedTaskRecorder->recordIdle($this->tickRun(...$idleTasks));
        }
    }

    private function tickRun(PlannedTask ...$tasks): PlannedRunModel
    {
        return new PlannedRunModel(PlannedTaskDriver::Tick, array_values($tasks));
    }
}
