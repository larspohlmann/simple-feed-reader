<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\EpubExport;
use App\Repository\EpubExportRepository;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Library\EpubExport\Model\EpubExportSweepReportModel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/** Builds the waiting exports step by step, oldest first, one sweep at a time; the worker and the tick call it. */
final readonly class EpubExportSweep
{
    public const int STEP_RESERVE_SECONDS = 5;

    private const string LOCK_NAME = 'epub-exports';

    private const float LOCK_TTL_SECONDS = 180.0;

    public function __construct(
        private EpubExportStep $step,
        private EpubExportRepository $exports,
        private EpubExportFiles $files,
        private LockFactory $lockFactory,
        private EntityManagerInterface $entityManager,
        private ManagerReopener $managerReopener,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function sweep(\DateTimeImmutable $deadline): EpubExportSweepReportModel
    {
        $lock = $this->lockFactory->createLock(self::LOCK_NAME, self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            return EpubExportSweepReportModel::none();
        }

        try {
            return $this->runSteps($lock, $deadline);
        } finally {
            $lock->release();
        }
    }

    private function runSteps(LockInterface $lock, \DateTimeImmutable $deadline): EpubExportSweepReportModel
    {
        $report = EpubExportSweepReportModel::none();
        while (!$report->failed && ($export = $this->exports->findNextUnfinished()) !== null) {
            if (!$this->hasTimeForAStep($deadline)) {
                return $report->addingLeftForTime(1);
            }
            try {
                $lock->refresh();
            } catch (LockExceptionInterface $exception) {
                $this->logger->warning('The lock on EPUB exports was lost.', ['exception' => $exception]);

                return $report;
            }
            $report = $this->runStep($export, $report->addingStep());
        }

        return $report;
    }

    private function hasTimeForAStep(\DateTimeImmutable $deadline): bool
    {
        return $this->clock->now()->modify(\sprintf('+%d seconds', self::STEP_RESERVE_SECONDS)) <= $deadline;
    }

    /** A crash ends the sweep, so one run never uses up all the starts of a step. */
    private function runStep(EpubExport $export, EpubExportSweepReportModel $report): EpubExportSweepReportModel
    {
        $exportId = $export->requireId();
        try {
            $this->runStepAndTidyUp($export);
        } catch (\Throwable $exception) {
            $this->logger->error('A step of an EPUB export crashed.', [
                'export' => $exportId,
                'exception' => $exception,
            ]);

            return $report->withFailure();
        }

        return $export->isUnfinished() ? $report : $report->addingFinished();
    }

    /** Another process may delete the export during the step: files first, then the row, so new files are left over. */
    private function runStepAndTidyUp(EpubExport $export): void
    {
        $exportId = $export->requireId();
        $userId = $export->getUser()->requireId();
        $crash = null;
        try {
            $this->step->runNext($export);
        } catch (\Throwable $exception) {
            $crash = $exception;
        }

        $this->managerReopener->ensureManagerOpen();
        $this->entityManager->clear();
        if ($this->exports->find($exportId) === null) {
            $this->files->removeExport($userId, $exportId);
        } elseif ($crash !== null) {
            throw $crash;
        }
    }
}
