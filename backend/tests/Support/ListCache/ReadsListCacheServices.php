<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Enum\UserChangeKind;
use App\Service\Foundation\UserChanges\Model\UserChangeModel;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\ListCache\DeclaredWrites;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListCachePool;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\MuteExemptionWrites;

trait ReadsListCacheServices
{
    private function countingBuilds(): CountingEntryListPages
    {
        $builds = self::getContainer()->get(CountingEntryListPages::class);
        self::assertInstanceOf(CountingEntryListPages::class, $builds);

        return $builds;
    }

    private function declaredWrites(): DeclaredWrites
    {
        $declaredWrites = self::getContainer()->get(DeclaredWrites::class);
        self::assertInstanceOf(DeclaredWrites::class, $declaredWrites);

        return $declaredWrites;
    }

    private function exemptionWrites(): MuteExemptionWrites
    {
        $exemptionWrites = self::getContainer()->get(MuteExemptionWrites::class);
        self::assertInstanceOf(MuteExemptionWrites::class, $exemptionWrites);

        return $exemptionWrites;
    }

    private function marks(): ListCacheMarks
    {
        $marks = self::getContainer()->get(ListCacheMarks::class);
        self::assertInstanceOf(ListCacheMarks::class, $marks);

        return $marks;
    }

    private function opens(): ListOpens
    {
        $opens = self::getContainer()->get(ListOpens::class);
        self::assertInstanceOf(ListOpens::class, $opens);

        return $opens;
    }

    private function store(): ListPageStore
    {
        $store = self::getContainer()->get(ListPageStore::class);
        self::assertInstanceOf(ListPageStore::class, $store);

        return $store;
    }

    private function pool(): ListCachePool
    {
        $pool = self::getContainer()->get(ListCachePool::class);
        self::assertInstanceOf(ListCachePool::class, $pool);

        return $pool;
    }

    private function userChanges(): UserChanges
    {
        $userChanges = self::getContainer()->get(UserChanges::class);
        self::assertInstanceOf(UserChanges::class, $userChanges);

        return $userChanges;
    }

    /** @return list<UserChangeKind> */
    private function collectRecordedKinds(int $userId): array
    {
        return array_map(
            static fn (UserChangeModel $change): UserChangeKind => $change->kind,
            $this->userChanges()->findSince($userId, 0)->changes,
        );
    }
}
