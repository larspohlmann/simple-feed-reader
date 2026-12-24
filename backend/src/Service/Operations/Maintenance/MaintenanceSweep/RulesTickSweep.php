<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Library\Rule\Model\RuleBackfillReportModel;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Search\Membership\Model\SweepBudgetModel;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'mutedTerms', priority: 28)]
final readonly class RulesTickSweep implements MaintenanceSweepInterface
{
    private const int BUDGET_SECONDS = 10;

    public function __construct(
        private RuleBackfill $backfill,
        private ClockInterface $clock,
    ) {
    }

    public function run(\DateTimeImmutable $deadline): RuleBackfillReportModel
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

    public function idleReport(): RuleBackfillReportModel
    {
        return RuleBackfillReportModel::none();
    }
}
