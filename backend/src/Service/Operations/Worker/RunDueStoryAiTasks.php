<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Curation\StoryAi\StoryAiSweep;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '5 minutes', schedule: 'worker')]
final readonly class RunDueStoryAiTasks
{
    public function __construct(
        private StoryAiSweep $storyAiSweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->storyAiSweep->runDue();
        $this->logger->info('Worker story AI tasks finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
