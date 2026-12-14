<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Social\Notification\Model\NotificationPollBudgetModel;
use App\Service\Social\Notification\NotificationPollSweep;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '5 minutes', schedule: 'worker')]
final readonly class PollSocialNotifications
{
    private const int ACCOUNTS = 20;

    public function __construct(
        private NotificationPollSweep $notificationPollSweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->notificationPollSweep->sweep(NotificationPollBudgetModel::accounts(self::ACCOUNTS));
        $this->logger->info('Worker notification poll finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
