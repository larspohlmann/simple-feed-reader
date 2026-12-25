<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Enum\TrendingWindow;
use App\Repository\TrendingEntryRepository;
use App\Repository\TrendingSnapshotRepository;
use App\Repository\UserRepository;
use App\Service\Curation\StoryAi\Model\DueWorkModel;
use App\Service\Curation\Trending\Exception\TrendingBuildBusyException;
use App\Service\Curation\Trending\Model\DueTrendingBuildModel;
use App\Service\Curation\Trending\Model\TrendingBuildReportModel;
use App\Service\Curation\Trending\Model\TrendingLastBuildsModel;
use App\Service\Curation\Trending\Model\TrendingRebuildReportModel;
use App\Service\Curation\Trending\SnapshotBuilder\SnapshotBuilderInterface;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Operations\Queue\Model\QueueBacklogModel;
use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueBacklogSource\QueueBacklogSourceInterface;
use Doctrine\DBAL\Exception\RetryableException;
use Psr\Log\LoggerInterface;

/**
 * Ticks, for every active Trending reader, a day window with news since its last update whose full build is not due,
 * then rebuilds each window whose snapshot is missing or as old as its interval and whose feeds have news since,
 * stalest first across readers; the worker and the tick call it.
 * A tick or build that finds another running, or loses a lock wait or a deadlock, is skipped and stays due.
 */
final readonly class TrendingRebuild implements QueueBacklogSourceInterface
{
    public function __construct(
        private SnapshotBuilderInterface $builder,
        private TrendingDayTick $dayTick,
        private TrendingSnapshotRepository $snapshots,
        private TrendingEntryRepository $entries,
        private UserRepository $users,
        private NaiveUtcClock $clock,
        private LoggerInterface $logger,
        private ManagerReopener $managerReopener,
    ) {
    }

    public function rebuildDue(): TrendingRebuildReportModel
    {
        return $this->rebuildDueWhere(static fn (): bool => true);
    }

    /** Starts due work only while time is left for it: at least as much as its last run took, or its estimate. */
    public function rebuildDueBefore(\DateTimeImmutable $deadline): TrendingRebuildReportModel
    {
        return $this->rebuildDueWhere(function (int $expectedMilliseconds) use ($deadline): bool {
            $remaining = $this->remainingMilliseconds($deadline);

            return $remaining > 0 && $remaining >= $expectedMilliseconds;
        });
    }

    public function queues(): array
    {
        return [QueueName::TrendingBuilds];
    }

    /** A build is due since its interval ran out or news arrived, whichever came later; a tick since its first news. */
    public function findBacklog(QueueName $queue): QueueBacklogModel
    {
        [$dueBuilds, $dueTicks] = $this->collectDueWork($this->clock->now());
        $work = DueWorkModel::none();
        foreach ($dueBuilds as $due) {
            $work = $work->plus(new DueWorkModel(1, $this->findBuildDueSince($due)));
        }
        foreach ($dueTicks as $due) {
            $work = $work->plus(new DueWorkModel(1, $this->findTickDueSince($due)));
        }

        return QueueBacklogModel::counted($work->count, $work->oldestDueSince);
    }

    private function findBuildDueSince(DueTrendingBuildModel $due): ?\DateTimeImmutable
    {
        $builtAt = $due->lastBuilds->findBuiltAt($due->window);
        if ($builtAt === null) {
            return null;
        }
        $firstNews = $this->entries->findFirstEntryCreatedAfter($due->userId, $builtAt);
        $intervalEnds = $builtAt->modify(\sprintf('+%d seconds', $due->window->rebuildIntervalSeconds()));

        return $firstNews === null ? $intervalEnds : max($intervalEnds, $firstNews);
    }

    private function findTickDueSince(DueTrendingBuildModel $due): ?\DateTimeImmutable
    {
        $updatedAt = $due->lastBuilds->findUpdatedAt($due->window);
        if ($updatedAt === null) {
            return null;
        }

        return $this->entries->findFirstWindowNewsAfter(
            $due->userId,
            $updatedAt,
            $due->window->startBefore($this->clock->now()),
        );
    }

    /** @param \Closure(int $expectedMilliseconds): bool $mayStart asked just before each due tick or build */
    private function rebuildDueWhere(\Closure $mayStart): TrendingRebuildReportModel
    {
        $skippedForTime = 0;
        $countingMayStart = static function (int $expectedMilliseconds) use ($mayStart, &$skippedForTime): bool {
            $isAllowed = $mayStart($expectedMilliseconds);
            $skippedForTime += $isAllowed ? 0 : 1;

            return $isAllowed;
        };
        $now = $this->clock->now();
        [$dueBuilds, $dueTicks] = $this->collectDueWork($now);
        $isOverdue = static fn (DueTrendingBuildModel $due): bool => $due->isOverdueAt($now);
        $overdueBuilds = $this->runBuilds(array_filter($dueBuilds, $isOverdue), $countingMayStart);
        $ticks = [];
        foreach ($dueTicks as $due) {
            if ($countingMayStart($due->lastBuilds->expectedTickMilliseconds())) {
                $ticks[] = $this->runUnlessBusy('tick', $due, fn () => $this->dayTick->tick($due->userId));
            }
        }
        $otherBuilds = array_filter($dueBuilds, static fn (DueTrendingBuildModel $due): bool => !$isOverdue($due));

        return new TrendingRebuildReportModel(
            [...$overdueBuilds, ...$this->runBuilds($otherBuilds, $countingMayStart)],
            array_values(array_filter($ticks)),
            $skippedForTime,
        );
    }

    /**
     * @param array<DueTrendingBuildModel> $dueBuilds
     * @param \Closure(int $expectedMilliseconds): bool $mayStart
     * @return list<TrendingBuildReportModel>
     */
    private function runBuilds(array $dueBuilds, \Closure $mayStart): array
    {
        $builds = [];
        foreach ($dueBuilds as $due) {
            if ($mayStart($due->lastBuilds->expectedDurationMilliseconds($due->window))) {
                $builds[] = $this->runUnlessBusy(
                    'build',
                    $due,
                    fn () => $this->builder->build($due->userId, $due->window),
                );
            }
        }

        return array_values(array_filter($builds));
    }

    /** @return array{list<DueTrendingBuildModel>, list<DueTrendingBuildModel>} the due builds and day ticks, stalest first */
    private function collectDueWork(\DateTimeImmutable $now): array
    {
        $builds = [];
        $ticks = [];
        foreach ($this->users->activeTrendingReaders($now) as $reader) {
            $userId = $reader->requireId();
            $lastBuilds = $this->snapshots->lastBuilds($userId);
            $dueWindows = array_filter(
                TrendingWindow::cases(),
                fn (TrendingWindow $window): bool => $this->isDue($userId, $lastBuilds, $window),
            );
            foreach ($dueWindows as $window) {
                $builds[] = new DueTrendingBuildModel($userId, $window, $lastBuilds);
            }
            if (!\in_array(TrendingWindow::Day, $dueWindows, true) && $this->hasDayNews($userId, $lastBuilds)) {
                $ticks[] = new DueTrendingBuildModel($userId, TrendingWindow::Day, $lastBuilds);
            }
        }

        return [self::sortStalestFirst($builds), self::sortStalestFirst($ticks)];
    }

    /**
     * @param list<DueTrendingBuildModel> $due
     * @return list<DueTrendingBuildModel>
     */
    private static function sortStalestFirst(array $due): array
    {
        usort($due, static fn (DueTrendingBuildModel $left, DueTrendingBuildModel $right): int => $left
            ->lastUpdatedTimestamp() <=> $right->lastUpdatedTimestamp());

        return $due;
    }

    /**
     * @template T of object
     * @param \Closure(): T $run
     * @return T|null null when it was skipped
     */
    private function runUnlessBusy(string $kind, DueTrendingBuildModel $due, \Closure $run): ?object
    {
        $context = ['user' => $due->userId, 'window' => $due->window->value];
        try {
            return $run();
        } catch (TrendingBuildBusyException) {
            $this->logger->debug(\sprintf('Trending %s skipped: another build is running.', $kind), $context);

            return null;
        } catch (RetryableException $exception) {
            $this->logger->warning(
                \sprintf('Trending %s skipped: the database gave up a lock.', $kind),
                [...$context, 'exception' => $exception],
            );
            // The failed transaction closed the entity manager; every later build would fail on it.
            $this->managerReopener->ensureManagerOpen();

            return null;
        }
    }

    private function hasDayNews(int $userId, TrendingLastBuildsModel $lastBuilds): bool
    {
        $updatedAt = $lastBuilds->findUpdatedAt(TrendingWindow::Day);

        return $updatedAt !== null && $this->entries->hasWindowNewsAfter(
            $userId,
            $updatedAt,
            TrendingWindow::Day->startBefore($this->clock->now()),
        );
    }

    private function isDue(int $userId, TrendingLastBuildsModel $lastBuilds, TrendingWindow $window): bool
    {
        $builtAt = $lastBuilds->findBuiltAt($window);
        if ($builtAt === null) {
            return true;
        }

        return $this->clock->now()->getTimestamp() >= $builtAt->getTimestamp() + $window->rebuildIntervalSeconds()
            && $this->entries->hasEntriesCreatedAfter($userId, $builtAt);
    }

    private function remainingMilliseconds(\DateTimeImmutable $deadline): int
    {
        return intdiv((int) $deadline->format('Uu') - (int) $this->clock->now()->format('Uu'), 1_000);
    }
}
