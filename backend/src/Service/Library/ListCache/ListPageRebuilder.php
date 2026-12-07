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
        private ListCacheSwitch $switch,
    ) {
    }

    public function rebuildDirty(): void
    {
        if (!$this->isCaching()) {
            return;
        }

        // Taken before any build, so a write landing during this tick raises the flag again for the next one.
        if ($this->marks->takeContentChanged()) {
            $this->marks->markUsersDirty($this->opens->findUsersWithOpens());
        }

        foreach ($this->marks->takeDirtyUsers(self::USERS_PER_TICK) as $userId) {
            $this->rebuildUser($userId);
        }
    }

    public function rebuildEveryone(): int
    {
        if (!$this->isCaching()) {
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
        // Dropping expired views bumps the generation too, so the opens are read before this rebuild's own bump.
        $viewKeys = $this->opens->findOpenedViewKeys($userId);
        // Advanced before any build, so a web fill that read the generation earlier cannot save over the rebuild.
        $generation = $this->store->advanceGeneration($userId);
        foreach ($viewKeys as $viewKey) {
            $view = ListViewModel::tryFromKey($viewKey);
            if ($view !== null) {
                $this->rebuildView($userId, $view, $generation);
            }
        }
        $this->entityManager->clear();
    }

    private function isCaching(): bool
    {
        return $this->switch->isOn() && $this->store->isAvailable();
    }

    private function rebuildView(int $userId, ListViewModel $view, int $generation): void
    {
        foreach (ListOrder::cases() as $order) {
            $pageJson = $this->pages->buildPageJson($view->toQuery($userId, $order));
            $this->store->savePageIfGeneration($userId, $view->formatPageKey($order), $pageJson, $generation);
        }
    }
}
