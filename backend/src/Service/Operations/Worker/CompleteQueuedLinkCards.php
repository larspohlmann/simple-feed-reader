<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Content\LinkCard\LinkCardSweep;
use App\Service\Content\LinkCard\Model\LinkCardBudgetModel;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class CompleteQueuedLinkCards
{
    private const int FETCHES = 5;

    public function __construct(
        private LinkCardSweep $linkCardSweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->linkCardSweep->sweep(LinkCardBudgetModel::fetches(self::FETCHES));
        $this->logger->info('Worker link-card sweep finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
