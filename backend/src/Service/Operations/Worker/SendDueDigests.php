<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Outbound\Mail\Digest\SendDueDigests as SendDueDigestsService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Delegates straight to SendDueDigests: nothing here re-derives dueness or second-guesses the service's report. */
#[AsPeriodicTask(frequency: '1 hour', schedule: 'worker')]
final readonly class SendDueDigests
{
    public function __construct(
        private SendDueDigestsService $sendDueDigests,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->sendDueDigests->run();

        $this->logger->info('Worker digest sweep finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
