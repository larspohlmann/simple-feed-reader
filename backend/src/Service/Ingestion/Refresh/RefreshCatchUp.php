<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh;

use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Ingestion\Refresh\Model\RefreshRequestModel;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunnerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Runs refresh passes back to back while feeds stay due; the first pass always runs. */
final readonly class RefreshCatchUp
{
    public function __construct(
        private RefreshRunnerInterface $refreshRunner,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function runUntil(\DateTimeImmutable $deadline, int $passBudgetSeconds): RefreshReportModel
    {
        $request = RefreshRequestModel::allDue($passBudgetSeconds);
        $pass = $this->refreshRunner->run($request);
        $report = $pass;

        while ($this->hasMoreToDo($pass) && $this->hasTimeForAPass($deadline, $passBudgetSeconds)) {
            $this->entityManager->clear();
            $pass = $this->refreshRunner->run($request->withoutPruning());
            if (RefreshReportModel::STATUS_BUSY === $pass->status) {
                return $report;
            }
            $report = $report->plus($pass);
        }

        return $report;
    }

    private function hasMoreToDo(RefreshReportModel $pass): bool
    {
        return RefreshReportModel::STATUS_PARTIAL === $pass->status && $pass->handled() > 0;
    }

    private function hasTimeForAPass(\DateTimeImmutable $deadline, int $passBudgetSeconds): bool
    {
        return $this->clock->now()->modify(\sprintf('+%d seconds', $passBudgetSeconds)) <= $deadline;
    }
}
