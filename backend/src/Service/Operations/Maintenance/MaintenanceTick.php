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
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use App\Service\Operations\PlannedTask\PlannedTaskRecorder;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Refresh first, then the sweeps, then the log spool. A refresh that aborted on a persistence failure skips the
 * sweeps that tick: the database just failed, so they wait for the next one; the spool touches no EntityManager and
 * ships anyway. A sweep that closes the manager has it reset before the next one runs.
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
        private int $tickWindowSeconds,
    ) {
    }

    public function run(): MaintenanceTickReportModel
    {
        return $this->plannedTaskRecorder->recordAround(
            $this->plannedRun(PlannedTask::MaintenanceTick),
            fn (): MaintenanceTickReportModel => $this->runTick(),
        );
    }

    private function runTick(): MaintenanceTickReportModel
    {
        $deadline = $this->clock->now()->modify(\sprintf('+%d seconds', $this->tickWindowSeconds));
        $refresh = $this->plannedTaskRecorder->recordAround(
            $this->plannedRun(PlannedTask::Refresh),
            fn (): RefreshReportModel => $this->refreshRunner->run(
                RefreshRequestModel::allDue(self::REFRESH_BUDGET_SECONDS),
            ),
        );
        $sweeps = $refresh->isAborted() ? $this->skippedSweeps() : $this->sweep($deadline);

        return new MaintenanceTickReportModel($refresh, $sweeps, $this->logSpoolShipper->ship());
    }

    private function sweep(\DateTimeImmutable $deadline): MaintenanceSweepsModel
    {
        $reports = [];
        foreach ($this->sweeps as $name => $sweep) {
            $this->managerReopener->ensureManagerOpen();
            $reports[$name] = $this->plannedTaskRecorder->recordAround(
                new PlannedRunModel(PlannedTaskDriver::Tick, $sweep->plannedTasks()),
                static fn (): VerdictReportInterface => $sweep->run($deadline),
            );
        }

        return MaintenanceSweepsModel::ran($reports);
    }

    private function skippedSweeps(): MaintenanceSweepsModel
    {
        $reports = [];
        foreach ($this->sweeps as $name => $sweep) {
            $this->plannedTaskRecorder->recordMissed(
                new PlannedRunModel(PlannedTaskDriver::Tick, $sweep->plannedTasks()),
                PlannedTaskMissReason::RefreshAborted,
            );
            $reports[$name] = $sweep->idleReport();
        }

        return MaintenanceSweepsModel::skippedAfterAbortedRefresh($reports);
    }

    private function plannedRun(PlannedTask $task): PlannedRunModel
    {
        return new PlannedRunModel(PlannedTaskDriver::Tick, [$task]);
    }
}
