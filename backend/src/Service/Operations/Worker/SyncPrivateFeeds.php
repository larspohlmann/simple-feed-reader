<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Social\Social\Model\PrivateFeedSyncBudgetModel;
use App\Service\Social\Social\PrivateFeedSyncSweep;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '10 minutes', schedule: 'worker')]
final readonly class SyncPrivateFeeds
{
    private const int ACCOUNTS = 10;

    public function __construct(
        private PrivateFeedSyncSweep $privateFeedSyncSweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->privateFeedSyncSweep->sweep(PrivateFeedSyncBudgetModel::accounts(self::ACCOUNTS));
        $this->logger->info('Worker private feed sync finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
