<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListOrder;
use App\Repository\UserRepository;
use App\Service\Library\ListCache\Model\ListPagesRebuildReportModel;
use App\Service\Library\ListCache\Model\ListViewModel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class ListPageRebuilder
{
    public const int WORKER_BUDGET_SECONDS = 50;

    public function __construct(
        private ListPageFiller $filler,
        private ListOpens $opens,
        private ListCacheMarks $marks,
        private ListPageStore $store,
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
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
        if ($token !== null) {
            $userIds = array_values(array_unique([...$userIds, ...$this->opens->findUsersWithOpens()]));
        }

        foreach ($userIds as $index => $userId) {
            if (!$this->rebuildUserBefore($userId, $deadline)) {
                $deferred = \array_slice($userIds, $index);
                $this->marks->markUsersDirty($deferred);

                return new ListPagesRebuildReportModel($index, \count($deferred));
            }
        }
        if ($token !== null) {
            $this->marks->recordContentSeen($token);
        }

        return new ListPagesRebuildReportModel(\count($userIds), 0);
    }

    public function rebuildEveryone(): int
    {
        if (!$this->store->isAvailable()) {
            return 0;
        }

        $userIds = $this->opens->findUsersWithOpens();
        foreach ($userIds as $userId) {
            $this->rebuildUser($userId);
        }

        return \count($userIds);
    }

    public function rebuildUser(int $userId): void
    {
        foreach ($this->findOpenedViews($userId) as $view) {
            $this->rebuildView($userId, $view);
        }
        $this->entityManager->clear();
    }

    /** @return bool false when the deadline cut the reader short */
    private function rebuildUserBefore(int $userId, \DateTimeImmutable $deadline): bool
    {
        foreach ($this->findOpenedViews($userId) as $view) {
            if ($this->clock->now() >= $deadline) {
                $this->entityManager->clear();

                return false;
            }
            $this->rebuildView($userId, $view);
        }
        $this->entityManager->clear();

        return true;
    }

    /**
     * @return list<ListViewModel>
     */
    private function findOpenedViews(int $userId): array
    {
        // Opens live in the cache, so a deleted account can still be listed there.
        if (!$this->users->hasUserWithId($userId)) {
            $this->opens->forgetUser($userId);

            return [];
        }

        $views = array_map(ListViewModel::tryFromKey(...), $this->opens->findOpenedViewKeys($userId));

        return array_values(array_filter($views, static fn (?ListViewModel $view): bool => $view !== null));
    }

    private function rebuildView(int $userId, ListViewModel $view): void
    {
        foreach (ListOrder::cases() as $order) {
            $this->filler->fillPage($view->toQuery($userId, $order), $view->formatPageKey($order));
        }
    }
}
