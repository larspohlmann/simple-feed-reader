<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Content\Transcript\Model\TranscriptBudgetModel;
use App\Service\Content\Transcript\TranscriptSweep;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class CompleteQueuedTranscripts
{
    private const int FETCHES = 5;

    public function __construct(
        private TranscriptSweep $transcriptSweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->transcriptSweep->sweep(TranscriptBudgetModel::fetches(self::FETCHES));
        $this->logger->info('Worker transcript sweep finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
