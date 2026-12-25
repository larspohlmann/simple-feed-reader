<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Library\EpubExport\EpubExportSweep;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class BuildEpubExports
{
    private const int BUDGET_SECONDS = 20;

    public function __construct(
        private EpubExportSweep $epubExportSweep,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->epubExportSweep->sweep(
            $this->clock->now()->modify(\sprintf('+%d seconds', self::BUDGET_SECONDS)),
        );
        $this->logger->info('Worker EPUB export sweep finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
