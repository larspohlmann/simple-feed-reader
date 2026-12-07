<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListOrder;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\Model\ListViewModel;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ListPageRebuilder
{
    public const int USERS_PER_TICK = 20;

    public function __construct(
        private ListPageStore $store,
        private ListOpens $opens,
        private ListCacheMarks $marks,
        private EntryListPagesInterface $pages,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function rebuildDirty(): void
    {
        if (!$this->store->isAvailable()) {
            return;
        }

        // Taken before any build, so a write landing during this tick raises the flag again for the next one.
        if ($this->marks->takeContentChanged()) {
            foreach ($this->opens->findUsersWithOpens() as $userId) {
                $this->marks->markUserDirty($userId);
            }
        }

        foreach ($this->marks->takeDirtyUsers(self::USERS_PER_TICK) as $userId) {
            $this->rebuildUser($userId);
        }
    }

    /** @return int the number of users whose opened views were rebuilt */
    public function rebuildEveryone(): int
    {
        if (!$this->store->isAvailable()) {
            return 0;
        }

        $this->store->flushPages();
        $userIds = $this->opens->findUsersWithOpens();
        foreach ($userIds as $userId) {
            $this->rebuildUser($userId);
        }

        return \count($userIds);
    }

    public function rebuildUser(int $userId): void
    {
        if (!$this->store->isAvailable()) {
            return;
        }

        foreach ($this->opens->findOpenedViewKeys($userId) as $viewKey) {
            $view = self::parseView($viewKey);
            if ($view !== null) {
                $this->rebuildView($userId, $view);
            }
        }
        $this->entityManager->clear();
    }

    private function rebuildView(int $userId, ListViewModel $view): void
    {
        foreach (ListOrder::cases() as $order) {
            $generation = $this->store->readGeneration($userId);
            $pageJson = $this->pages->buildPageJson($view->toQuery($userId, $order));
            $this->store->savePageIfGeneration($userId, $view->pageKey($order), $pageJson, $generation);
        }
    }

    private static function parseView(string $viewKey): ?ListViewModel
    {
        try {
            return ListViewModel::fromKey($viewKey);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
