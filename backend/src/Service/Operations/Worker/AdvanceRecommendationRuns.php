<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Curation\Recommendation\Run\Model\RecommendationDriverKind;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Runs one WorkerRunSweep per ten-second firing and claims the persistent worker's liveness key, which the settings
 * card reads to tell whether an install still needs a cron.
 */
#[AsPeriodicTask(frequency: '10 seconds', schedule: 'worker')]
final readonly class AdvanceRecommendationRuns
{
    public function __construct(private WorkerRunSweep $sweep)
    {
    }

    public function __invoke(): VerdictReportInterface
    {
        return RunVerdict::fromWorkDone($this->sweep->sweep(RecommendationDriverKind::PersistentWorker));
    }
}
