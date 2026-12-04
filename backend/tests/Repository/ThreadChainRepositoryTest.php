<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Repository\RowIds;
use App\Repository\ThreadChainRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\StoresThreads;

final class ThreadChainRepositoryTest extends DbTestCase
{
    use StoresThreads;

    public function testItListsTwentyLevelsDeepestFirst(): void
    {
        [$root, $chain] = $this->persistThread($this->persistFeed(), 20);

        $descendantIds = $this->repository()->findDescendantIdsDeepestFirst([$root->requireId()]);

        self::assertSame(array_reverse(self::idsOf($chain)), $descendantIds);
    }

    public function testABranchIsListedWithItsLevel(): void
    {
        $feed = $this->persistFeed();
        [$root, $chain] = $this->persistThread($feed, 2);
        $sibling = $this->persistEntry($feed, 'Thread sibling');
        $sibling->setParent($root);
        $this->entityManager->flush();

        $descendantIds = $this->repository()->findDescendantIdsDeepestFirst([$root->requireId()]);

        self::assertSame($chain[1]->requireId(), $descendantIds[0]);
        self::assertEqualsCanonicalizing(
            [$chain[0]->requireId(), $sibling->requireId()],
            \array_slice($descendantIds, 1),
        );
        self::assertCount(3, $descendantIds);
    }

    public function testARootWithoutContinuationsHasNoDescendants(): void
    {
        $root = $this->persistEntry($this->persistFeed(), 'Lone post');

        self::assertSame([], $this->repository()->findDescendantIdsDeepestFirst([$root->requireId()]));
        self::assertSame([], $this->repository()->findDescendantIdsDeepestFirst([]));
    }

    public function testItListsTheChainsGuidsByFeed(): void
    {
        $feed = $this->persistFeed();
        [$root, $chain] = $this->persistThread($feed, 2);

        $guidsByFeed = $this->repository()->findDescendantGuidsByFeed([$root->requireId()]);

        self::assertSame([$feed->requireId()], array_keys($guidsByFeed));
        self::assertEqualsCanonicalizing(
            array_map(static fn (Entry $continuation): string => $continuation->getGuid(), $chain),
            $guidsByFeed[$feed->requireId()],
        );
    }

    private function repository(): ThreadChainRepository
    {
        return new ThreadChainRepository($this->entityManager, new RowIds($this->entityManager));
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private static function idsOf(array $entries): array
    {
        return array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
    }
}
