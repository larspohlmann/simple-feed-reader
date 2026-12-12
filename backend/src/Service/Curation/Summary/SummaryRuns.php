<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary;

use App\Entity\AiProviderSettings;
use App\Entity\SummaryRun;
use App\Entity\User;
use App\Enum\RunLogOwner;
use App\Repository\RecommendationRunLogRepository;
use App\Repository\SummaryRunRepository;
use App\Service\Curation\Ai\Support\ProviderHost;
use App\Service\Curation\Recommendation\Run\Support\RunLogRetention;
use App\Service\Curation\Summary\Model\SummaryTargetModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use Doctrine\ORM\EntityManagerInterface;

/** The run one summary generation bills. */
final readonly class SummaryRuns
{
    public function __construct(
        private SummaryRunRepository $summaryRuns,
        private RecommendationRunLogRepository $logs,
        private EntityManagerInterface $entityManager,
        private NaiveUtcClock $clock,
    ) {
    }

    /** Opens the run and keeps call logs only for the newest RunLogRetention::RUNS summary runs. */
    public function open(User $user, SummaryTargetModel $target, AiProviderSettings $connection): SummaryRun
    {
        $run = new SummaryRun($user, $target->entry, $target->sharedLink, $this->clock->now());
        $run->stampProvider(ProviderHost::parseHost($connection), $connection->getModel());
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $this->logs->deleteForUserOutside(
            $user,
            RunLogOwner::SummaryRun,
            $this->summaryRuns->findNewestIdsForUser($user, RunLogRetention::RUNS),
        );

        return $run;
    }
}
