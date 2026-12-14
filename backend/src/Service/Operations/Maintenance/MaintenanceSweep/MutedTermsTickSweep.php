<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Library\Mute\Model\MutedTermBackfillReportModel;
use App\Service\Library\Mute\MutedTermBackfill;
use App\Service\Library\Search\Membership\Model\SweepBudgetModel;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'mutedTerms', priority: 28)]
final readonly class MutedTermsTickSweep implements MaintenanceSweepInterface
{
    private const int BUDGET_SECONDS = 10;

    public function __construct(
        private MutedTermBackfill $backfill,
        private ClockInterface $clock,
    ) {
    }

    public function run(\DateTimeImmutable $deadline): MutedTermBackfillReportModel
    {
        $now = $this->clock->now();

        return $this->backfill->sweep(
            SweepBudgetModel::remainingUntil($deadline, $now, self::BUDGET_SECONDS)->deadlineFrom($now),
        );
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::MutedTerms];
    }

    public function idleReport(): MutedTermBackfillReportModel
    {
        return MutedTermBackfillReportModel::none();
    }
}
