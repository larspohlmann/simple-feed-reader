<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Repository\PostRemovalRepository;
use App\Repository\RowIds;
use App\Repository\ThreadChainRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\StoresThreads;

final class PostRemovalRepositoryTest extends DbTestCase
{
    use StoresThreads;

    public function testDeletingARootDeletesItsTwentyDeepChain(): void
    {
        $feed = $this->persistFeed();
        [$root, $chain] = $this->persistThread($feed, 20);
        $bystander = $this->persistEntry($feed, 'Bystander');
        $rootId = $root->requireId();
        $chainIds = array_map(static fn (Entry $continuation): int => $continuation->requireId(), $chain);

        $deletedIds = $this->repository()->deleteEntries([$rootId]);

        self::assertSame([...array_reverse($chainIds), $rootId], $deletedIds);
        $this->entityManager->clear();
        self::assertSame(
            [$bystander->requireId()],
            array_map(
                static fn (Entry $entry): int => $entry->requireId(),
                $this->entityManager->getRepository(Entry::class)->findAll(),
            ),
        );
    }

    public function testNoIdsDeleteNothing(): void
    {
        self::assertSame([], $this->repository()->deleteEntries([]));
    }

    private function repository(): PostRemovalRepository
    {
        return new PostRemovalRepository(
            $this->entityManager,
            new ThreadChainRepository($this->entityManager, new RowIds($this->entityManager)),
        );
    }
}
