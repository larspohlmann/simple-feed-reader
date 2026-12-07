<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListPageStore;

final class ListPageStoreTest extends RedisListCacheTestCase
{
    private const string PAGE_KEY = 'all|desc';

    public function testSavesAndFindsAPage(): void
    {
        $store = $this->requireStore();

        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertTrue($store->savePageIfGeneration(1, self::PAGE_KEY, '{"items":[]}', $store->readGeneration(1)));
        self::assertSame('{"items":[]}', $store->findPage(1, self::PAGE_KEY));
    }

    public function testStaleGenerationIsNotSaved(): void
    {
        $store = $this->requireStore();
        $generation = $store->readGeneration(1);

        $store->evictUser(1);

        self::assertFalse($store->savePageIfGeneration(1, self::PAGE_KEY, '{}', $generation));
        self::assertNull($store->findPage(1, self::PAGE_KEY));
    }

    public function testPatchBumpsGenerationAndRewritesPages(): void
    {
        $store = $this->requireStore();
        $generation = $store->readGeneration(1);
        $store->savePageIfGeneration(1, 'all|desc', 'one', $generation);
        $store->savePageIfGeneration(1, 'unread|desc', 'two', $generation);

        $store->patchPages(
            1,
            static fn (string $pageKey, string $json): ?string => 'unread|desc' === $pageKey ? null : $json . '!',
        );

        self::assertSame($generation + 1, $store->readGeneration(1));
        self::assertSame('one!', $store->findPage(1, 'all|desc'));
        self::assertNull($store->findPage(1, 'unread|desc'));
        self::assertFalse($store->savePageIfGeneration(1, 'all|desc', 'late', $generation));
    }

    public function testEvictUserLeavesOtherUsers(): void
    {
        $store = $this->requireStore();
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'mine', $store->readGeneration(1));
        $store->savePageIfGeneration(2, self::PAGE_KEY, 'theirs', $store->readGeneration(2));

        $store->evictUser(1);

        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertSame('theirs', $store->findPage(2, self::PAGE_KEY));
    }

    public function testDeleteViewPagesDropsBothOrdersOfTheGivenViewsOnly(): void
    {
        $store = $this->requireStore();
        $generation = $store->readGeneration(1);
        $store->savePageIfGeneration(1, 'all|desc', 'page', $generation);
        $store->savePageIfGeneration(1, 'all|asc', 'page', $generation);
        $store->savePageIfGeneration(1, 'tag|asc', 'page', $generation);
        $store->savePageIfGeneration(1, 'unread|desc', 'kept', $generation);

        $store->deleteViewPages(1, ['all', 'tag']);

        self::assertNull($store->findPage(1, 'all|desc'));
        self::assertNull($store->findPage(1, 'all|asc'));
        self::assertNull($store->findPage(1, 'tag|asc'));
        self::assertSame('kept', $store->findPage(1, 'unread|desc'));
    }

    public function testAFillThatReadTheGenerationBeforeItsViewWasDroppedIsNotSaved(): void
    {
        $store = $this->requireStore();
        $generation = $store->readGeneration(1);

        $store->deleteViewPages(1, ['all']);

        self::assertFalse($store->savePageIfGeneration(1, 'all|desc', 'late', $generation));
        self::assertNull($store->findPage(1, 'all|desc'));
    }

    public function testFlushPagesDropsEveryUsersPages(): void
    {
        $store = $this->requireStore();
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'page', $store->readGeneration(1));
        $store->savePageIfGeneration(2, self::PAGE_KEY, 'page', $store->readGeneration(2));

        $store->flushPages();

        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertNull($store->findPage(2, self::PAGE_KEY));
    }

    public function testAdvanceGenerationReturnsTheRaisedGeneration(): void
    {
        $store = $this->requireStore();
        $generation = $store->readGeneration(1);

        self::assertSame($generation + 1, $store->advanceGeneration(1));
        self::assertSame($generation + 1, $store->readGeneration(1));
    }

    public function testEvictionAndPatchesFindPagesByScan(): void
    {
        $store = $this->requireStore();
        $generation = $store->readGeneration(1);
        $store->savePageIfGeneration(1, 'all|desc', 'evicted', $generation);
        $store->savePageIfGeneration(1, 'unread|desc', 'patched', $generation);

        $store->patchPages(1, static fn (string $pageKey, string $json): string => $json . '!');
        self::assertSame('patched!', $store->findPage(1, 'unread|desc'));

        $store->evictUser(1);
        self::assertNull($store->findPage(1, 'all|desc'));
        self::assertNull($store->findPage(1, 'unread|desc'));
    }

    public function testAReleaseReadsNoPageAnotherReleaseStored(): void
    {
        $connection = $this->requireConnection();
        $older = new ListPageStore($connection);
        $older->savePageIfGeneration(1, self::PAGE_KEY, 'old shape', $older->readGeneration(1));
        $newer = new ListPageStore($this->requireConnection('newer-release'));

        self::assertNull($newer->findPage(1, self::PAGE_KEY));

        $newer->flushPages();
        self::assertNull($older->findPage(1, self::PAGE_KEY));
    }

    private function requireStore(): ListPageStore
    {
        return new ListPageStore($this->requireConnection());
    }
}
