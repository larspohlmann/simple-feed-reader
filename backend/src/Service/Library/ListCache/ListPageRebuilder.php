<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListOrder;
use App\Repository\UserRepository;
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
        private UserChanges $userChanges,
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

        $rebuilt = $this->rebuildUsersBefore($userIds, $deadline);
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
        $this->rebuildUsersBefore($userIds, new \DateTimeImmutable(self::NO_DEADLINE));

        return \count($userIds);
    }

    public function rebuildUser(int $userId): void
    {
        if ($this->store->isAvailable()) {
            $this->rebuildUsersBefore([$userId], new \DateTimeImmutable(self::NO_DEADLINE));
        }
    }

    /**
     * @param list<int> $userIds
     *
     * @return int how many readers, from the first, were rebuilt before the deadline
     */
    private function rebuildUsersBefore(array $userIds, \DateTimeImmutable $deadline): int
    {
        // Opens live in the cache, so a deleted account can still be listed there.
        $existing = array_flip($this->users->findExistingIds($userIds));
        foreach ($userIds as $index => $userId) {
            if (!isset($existing[$userId])) {
                $this->opens->forgetUser($userId);
            } elseif (!$this->rebuildUserBefore($userId, $deadline)) {
                return $index;
            }
        }

        return \count($userIds);
    }

    /** @return bool false when the deadline cut the reader short */
    private function rebuildUserBefore(int $userId, \DateTimeImmutable $deadline): bool
    {
        $stamp = null;
        foreach ($this->findOpenedViews($userId) as $view) {
            if ($this->clock->now() >= $deadline) {
                $this->entityManager->clear();

                return false;
            }
            $stamp ??= $this->userChanges->findLatestId($userId);
            $this->rebuildView($userId, $view, $stamp);
        }
        $this->entityManager->clear();

        return true;
    }

    /**
     * @return list<ListViewModel>
     */
    private function findOpenedViews(int $userId): array
    {
        $views = array_map(ListViewModel::tryFromKey(...), $this->opens->findOpenedViewKeys($userId));

        return array_values(array_filter($views, static fn (?ListViewModel $view): bool => $view !== null));
    }

    private function rebuildView(int $userId, ListViewModel $view, int $stamp): void
    {
        foreach (ListOrder::cases() as $order) {
            $this->filler->fillPageWithStamp($view->toQuery($userId, $order), $view->formatPageKey($order), $stamp);
        }
    }
}
