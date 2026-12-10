<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Curation\Recommendation\Profile\ProfileRunSweep;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Only starts due profile runs; WorkerRunSweep ticks them. */
#[AsPeriodicTask(frequency: '5 minutes', schedule: 'worker')]
final readonly class StartDueProfileRuns
{
    public function __construct(private ProfileRunSweep $profileRuns)
    {
    }

    public function __invoke(): void
    {
        $this->profileRuns->startDueRuns();
    }
}
