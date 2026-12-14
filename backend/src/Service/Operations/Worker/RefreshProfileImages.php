<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Social\Social\Model\ProfileCallBudgetModel;
use App\Service\Social\Social\ProfileImageSweep;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '10 minutes', schedule: 'worker')]
final readonly class RefreshProfileImages
{
    private const int CALLS = 2;

    public function __construct(
        private ProfileImageSweep $profileImageSweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->profileImageSweep->sweep(ProfileCallBudgetModel::calls(self::CALLS));
        $this->logger->info('Worker profile picture sweep finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
