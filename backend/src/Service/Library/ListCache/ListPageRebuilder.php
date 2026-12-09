<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListOrder;
use App\Service\Library\ListCache\Model\ListViewModel;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ListPageRebuilder
{
    public function __construct(
        private ListPageFiller $filler,
        private ListOpens $opens,
        private ListCacheMarks $marks,
        private ListPageStore $store,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function rebuildDirty(): void
    {
        if (!$this->store->isAvailable()) {
            return;
        }

        // Read before any build, so a content write landing during this run leaves a token it has not seen.
        $token = $this->marks->findUnseenContentToken();
        $userIds = $this->marks->takeDirtyUsers();
        if ($token !== null) {
            $userIds = array_values(array_unique([...$userIds, ...$this->opens->findUsersWithOpens()]));
        }

        foreach ($userIds as $userId) {
            $this->rebuildUser($userId);
        }
        if ($token !== null) {
            $this->marks->recordContentSeen($token);
        }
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
        foreach ($this->opens->findOpenedViewKeys($userId) as $viewKey) {
            $view = ListViewModel::tryFromKey($viewKey);
            if ($view !== null) {
                $this->rebuildView($userId, $view);
            }
        }
        $this->entityManager->clear();
    }

    private function rebuildView(int $userId, ListViewModel $view): void
    {
        foreach (ListOrder::cases() as $order) {
            $this->filler->fillPage($view->toQuery($userId, $order), $view->formatPageKey($order));
        }
    }
}
