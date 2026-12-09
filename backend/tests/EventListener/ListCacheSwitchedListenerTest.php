<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Enum\ListCacheStore;
use App\Service\Library\ListCache\Model\StoredListPageModel;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ListCacheSwitchedListenerTest extends KernelTestCase
{
    use ReadsListCacheServices;
    use SwitchesListCache;

    private const string PAGE_KEY = 'v=all;s=;t=;g=;n=|desc';
    private const int READER_ID = 9002;

    protected function setUp(): void
    {
        parent::setUp();
        self::switchToEmptyListCacheStore(ListCacheStore::Filesystem);
    }

    public function testSwitchingClearsThePoolThatWasInUse(): void
    {
        $this->storePage();

        self::storeListCacheStore(ListCacheStore::Off);
        self::storeListCacheStore(ListCacheStore::Filesystem);

        self::assertNull($this->store()->findPage(self::READER_ID, self::PAGE_KEY));
    }

    public function testSavingWithoutAChangeClearsNothing(): void
    {
        $this->storePage();

        self::storeListCacheStore(ListCacheStore::Filesystem);

        self::assertSame('page', $this->store()->findPage(self::READER_ID, self::PAGE_KEY)?->json);
    }

    private function storePage(): void
    {
        $now = new \DateTimeImmutable('2026-12-09T10:00:00Z');
        self::assertTrue(
            $this->store()->savePage(self::READER_ID, self::PAGE_KEY, new StoredListPageModel('page', 0, $now, $now)),
        );
    }
}
