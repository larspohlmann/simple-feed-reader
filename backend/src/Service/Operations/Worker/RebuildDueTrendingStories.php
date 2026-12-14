<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Curation\Trending\TrendingRebuild;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '5 minutes', schedule: 'worker')]
final readonly class RebuildDueTrendingStories
{
    public function __construct(
        private TrendingRebuild $trendingRebuild,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->trendingRebuild->rebuildDue();
        $this->logger->info('Worker trending rebuild finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
