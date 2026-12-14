<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Repository\FailedMessageRepository;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Daily housekeeping: a stuck worker must not grow the failure transport without bound. */
#[AsPeriodicTask(frequency: '1 day', schedule: 'worker')]
final readonly class PurgeFailedMessages
{
    private const int RETENTION_DAYS = 30;

    public function __construct(
        private FailedMessageRepository $failedMessages,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        return RunVerdict::fromWorkDone($this->failedMessages->deleteFailedBefore(
            $this->clock->now()->modify(sprintf('-%d days', self::RETENTION_DAYS)),
        ));
    }
}
