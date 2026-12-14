<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Social\Bluesky\HiddenProfileSwitchSweep;
use App\Service\Social\Social\Model\ProfileCallBudgetModel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '10 minutes', schedule: 'worker')]
final readonly class SwitchHiddenProfileFeeds
{
    private const int CALLS = 1;

    public function __construct(
        private HiddenProfileSwitchSweep $hiddenProfileSwitchSweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->hiddenProfileSwitchSweep->sweep(ProfileCallBudgetModel::calls(self::CALLS));
        $this->logger->info('Worker hidden-profile switch finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
