<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker\Handler;

use App\Service\Library\Mute\MutedTermBackfill;
use App\Service\Operations\Worker\Message\BackfillMutedTerms;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class BackfillMutedTermsHandler
{
    private const int BUDGET_SECONDS = 60;

    public function __construct(
        private MutedTermBackfill $backfill,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(BackfillMutedTerms $message): void
    {
        $deadline = \DateTimeImmutable::createFromInterface($this->clock->now())
            ->modify(sprintf('+%d seconds', self::BUDGET_SECONDS));
        $report = $this->backfill->sweep($deadline);
        $this->logger->info('Worker muted-term backfill finished.', ['report' => $report->toLogContext()]);
    }
}
