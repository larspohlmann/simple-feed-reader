<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Curation\Recommendation\Run\ForYouSweep;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Only starts due runs; advancing them stays AdvanceRecommendationRuns' job, so the two never share a message. */
#[AsPeriodicTask(frequency: '5 minutes', schedule: 'worker')]
final readonly class StartDueRecommendationRuns
{
    public function __construct(
        private ForYouSweep $sweep,
    ) {
    }

    public function __invoke(): void
    {
        $this->sweep->startDueRuns();
    }
}
