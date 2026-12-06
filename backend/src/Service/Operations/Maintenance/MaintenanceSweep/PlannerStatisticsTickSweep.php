<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Repository\PlannerStatisticsRepository;
use App\Service\Operations\Maintenance\Model\PlannerStatisticsRefreshReportModel;
use Doctrine\DBAL\Exception as DbalException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The worker's daily statistics refresh, for installs the maintenance tick drives instead. A failed attempt counts
 * as the day's: a locked or read-only database is retried tomorrow, not on every tick.
 */
#[AsTaggedItem(index: 'plannerStatistics', priority: 3)]
final readonly class PlannerStatisticsTickSweep implements MaintenanceSweepInterface
{
    private const string REFRESHED_KEY = 'refreshed';
    private const int ONE_DAY_SECONDS = 86400;
    private const int ANALYZE_BUDGET_SECONDS = 5;

    public function __construct(
        private PlannerStatisticsRepository $plannerStatistics,
        #[Autowire(service: 'planner_statistics.cache')]
        private CacheItemPoolInterface $refreshedCache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function run(\DateTimeImmutable $deadline): PlannerStatisticsRefreshReportModel
    {
        if ($this->plannerStatistics->isKeptByTheDatabase()) {
            return PlannerStatisticsRefreshReportModel::none();
        }
        $refreshedToday = $this->refreshedCache->getItem(self::REFRESHED_KEY);
        if ($refreshedToday->isHit() || !$this->fitsBefore($deadline)) {
            return PlannerStatisticsRefreshReportModel::none();
        }

        $this->refreshedCache->save($refreshedToday->set(true)->expiresAfter(self::ONE_DAY_SECONDS));
        try {
            $this->plannerStatistics->refresh();
        } catch (DbalException $exception) {
            $this->logger->warning('SQLite planner statistics not refreshed', ['exception' => $exception]);

            return PlannerStatisticsRefreshReportModel::failed();
        }

        return PlannerStatisticsRefreshReportModel::refreshed();
    }

    public function idleReport(): PlannerStatisticsRefreshReportModel
    {
        return PlannerStatisticsRefreshReportModel::none();
    }

    private function fitsBefore(\DateTimeImmutable $deadline): bool
    {
        return $this->clock->now()->modify(\sprintf('+%d seconds', self::ANALYZE_BUDGET_SECONDS)) <= $deadline;
    }
}
