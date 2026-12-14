<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Library\ListCache\ListCacheUpkeep;
use Psr\Clock\ClockInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class RebuildListPages
{
    private const int BUDGET_SECONDS = 50;

    public function __construct(
        private ListCacheUpkeep $upkeep,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        return $this->upkeep->runTick($this->clock->now()->modify(\sprintf('+%d seconds', self::BUDGET_SECONDS)));
    }
}
