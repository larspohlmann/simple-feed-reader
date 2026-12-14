<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Outbound\Image\ImageVerificationSweep;
use App\Service\Outbound\Image\Model\ImageVerificationBudgetModel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class VerifyPendingImages
{
    private const int PASS_SECONDS = 15;

    public function __construct(
        private ImageVerificationSweep $imageVerificationSweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->imageVerificationSweep->verifyDue(ImageVerificationBudgetModel::seconds(self::PASS_SECONDS));
        $this->logger->info('Worker image verification sweep finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
