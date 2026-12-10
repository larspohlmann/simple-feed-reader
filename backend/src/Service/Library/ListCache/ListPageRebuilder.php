<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListOrder;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\ListCache\Model\ListPagesRebuildReportModel;
use App\Service\Library\ListCache\Model\ListViewModel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class ListPageRebuilder
{
    private const string NO_DEADLINE = '9999-12-31';

    public function __construct(
        private ListPageFiller $filler,
        private ListOpens $opens,
        private ListCacheMarks $marks,
        private ListPageStore $store,
        private CurrentListPages $currentPages,
        private UserChanges $userChanges,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function rebuildDirty(\DateTimeImmutable $deadline): ListPagesRebuildReportModel
    {
        if (!$this->store->isAvailable()) {
            return new ListPagesRebuildReportModel(0, 0);
        }

        // Read before any build, so a content write landing during this run leaves a token it has not seen.
        $token = $this->marks->findUnseenContentToken();
        $userIds = $this->marks->takeDirtyUsers();
        $findPages = $this->findStalePages(...);
        if ($token !== null) {
            $userIds = array_values(array_unique([...$userIds, ...$this->opens->findUsersWithOpens()]));
            $findPages = $this->findOpenedPages(...);
        }

        $rebuilt = $this->rebuildUsersBefore($userIds, $deadline, $findPages);
        $deferred = \array_slice($userIds, $rebuilt);
        if ($deferred !== []) {
            $this->marks->markUsersDirty($deferred);
        } elseif ($token !== null) {
            $this->marks->recordContentSeen($token);
        }

        return new ListPagesRebuildReportModel($rebuilt, \count($deferred));
    }

    public function rebuildEveryone(): int
    {
        if (!$this->store->isAvailable()) {
            return 0;
        }

        $userIds = $this->opens->findUsersWithOpens();
        $this->rebuildUsersBefore($userIds, new \DateTimeImmutable(self::NO_DEADLINE), $this->findOpenedPages(...));

        return \count($userIds);
    }

    public function rebuildUser(int $userId): void
    {
        if ($this->store->isAvailable()) {
            $this->rebuildUserBefore($userId, new \DateTimeImmutable(self::NO_DEADLINE), $this->findOpenedPages(...));
        }
    }

    public function rebuildStaleViews(int $userId): void
    {
        if ($this->store->isAvailable()) {
            $this->rebuildUserBefore($userId, new \DateTimeImmutable(self::NO_DEADLINE), $this->findStalePages(...));
        }
    }

    /**
     * @param list<int> $userIds
     * @param \Closure(int): list<array{ListViewModel, non-empty-list<ListOrder>}> $findPages
     *
     * @return int how many readers, from the first, were rebuilt before the deadline
     */
    private function rebuildUsersBefore(array $userIds, \DateTimeImmutable $deadline, \Closure $findPages): int
    {
        foreach ($userIds as $index => $userId) {
            if (!$this->rebuildUserBefore($userId, $deadline, $findPages)) {
                return $index;
            }
        }

        return \count($userIds);
    }

    /**
     * @param \Closure(int): list<array{ListViewModel, non-empty-list<ListOrder>}> $findPages
     *
     * @return bool false when the deadline cut the reader short
     */
    private function rebuildUserBefore(int $userId, \DateTimeImmutable $deadline, \Closure $findPages): bool
    {
        if ($this->isPast($deadline)) {
            return false;
        }
        $stamp = null;
        foreach ($findPages($userId) as [$view, $orders]) {
            if ($this->isPast($deadline)) {
                $this->entityManager->clear();

                return false;
            }
            $stamp ??= $this->userChanges->findLatestId($userId);
            foreach ($orders as $order) {
                $this->filler->fillPageWithStamp($view->toQuery($userId, $order), $view->formatPageKey($order), $stamp);
            }
        }
        $this->entityManager->clear();

        return true;
    }

    private function isPast(\DateTimeImmutable $deadline): bool
    {
        return $this->clock->now() >= $deadline;
    }

    /**
     * @return list<array{ListViewModel, non-empty-list<ListOrder>}>
     */
    private function findStalePages(int $userId): array
    {
        $pages = [];
        foreach ($this->findOpenedViews($userId) as $view) {
            $orders = array_filter(
                ListOrder::cases(),
                fn (ListOrder $order): bool => $this->currentPages->findCurrentPage($userId, $view, $order) === null,
            );
            if ($orders !== []) {
                $pages[] = [$view, array_values($orders)];
            }
        }

        return $pages;
    }

    /**
     * @return list<array{ListViewModel, non-empty-list<ListOrder>}>
     */
    private function findOpenedPages(int $userId): array
    {
        return array_map(
            static fn (ListViewModel $view): array => [$view, ListOrder::cases()],
            $this->findOpenedViews($userId),
        );
    }

    /**
     * @return list<ListViewModel>
     */
    private function findOpenedViews(int $userId): array
    {
        $views = array_map(ListViewModel::tryFromKey(...), $this->opens->findOpenedViewKeys($userId));

        return array_values(array_filter($views, static fn (?ListViewModel $view): bool => $view !== null));
    }
}
