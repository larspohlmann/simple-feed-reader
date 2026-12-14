<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Content\LinkResolution\LinkResolutionSweep;
use App\Service\Content\LinkResolution\Model\LinkResolutionBudgetModel;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class ResolvePendingLinks
{
    public function __construct(
        private LinkResolutionSweep $linkResolutionSweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->linkResolutionSweep->resolvePending(LinkResolutionBudgetModel::perPass());
        $this->logger->info('Worker link resolution finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
