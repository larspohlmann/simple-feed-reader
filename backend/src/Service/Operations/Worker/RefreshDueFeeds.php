<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Ingestion\Refresh\Model\RefreshRequestModel;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Delegates straight to RefreshRunner: nothing here re-derives `remaining` or second-guesses the runner's report.
 * Pruning is CleanUpEntries' job, every five minutes rather than every minute.
 */
#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class RefreshDueFeeds
{
    /**
     * Generous compared with the HTTP endpoints' 20-25 s: the worker has no
     * FastCGI window to fit. Feeds the budget skips are picked up by the next
     * firing, so the cap only bounds one firing's work.
     */
    private const int BUDGET_SECONDS = 120;

    public function __construct(
        private RefreshRunner $refreshRunner,
        private RefreshWarmUp $warmUp,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $request = RefreshRequestModel::allDue(self::BUDGET_SECONDS)
            ->withoutPruning()
            ->limitedTo($this->warmUp->nextBatchLimit());
        $report = $this->refreshRunner->run($request);

        // 'busy' is healthy here: a user-driven refresh holds the global lock
        // and is doing the same work; this firing simply yields to it.
        $this->logger->info('Worker refresh sweep finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
