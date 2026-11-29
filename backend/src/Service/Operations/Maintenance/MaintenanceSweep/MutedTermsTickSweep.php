<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Service\Library\Mute\Model\MutedTermBackfillReportModel;
use App\Service\Library\Mute\MutedTermBackfill;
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
        $budgetEnd = \DateTimeImmutable::createFromInterface($this->clock->now())
            ->modify(sprintf('+%d seconds', self::BUDGET_SECONDS));

        return $this->backfill->sweep(min($deadline, $budgetEnd));
    }

    public function idleReport(): MutedTermBackfillReportModel
    {
        return MutedTermBackfillReportModel::none();
    }
}
