<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\RequiresListCacheRedis;
use App\Tests\Support\ListCache\SwitchesListCache;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ListCacheSwitchedListenerTest extends KernelTestCase
{
    use ReadsListCacheServices;
    use RequiresListCacheRedis;
    use SwitchesListCache;

    private const string PAGE_KEY = 'v=all;s=;t=;g=;n=|desc';
    private const int READER_ID = 9002;

    protected function setUp(): void
    {
        parent::setUp();
        self::requireRedisUrl();
    }

    public function testTurningItOffFlushes(): void
    {
        $this->storePage();

        self::storeListCacheEnabled(false);

        self::assertNull($this->store()->findPage(self::READER_ID, self::PAGE_KEY));
    }

    public function testTurningItOnFlushesToo(): void
    {
        self::storeListCacheEnabled(false);
        $this->storePage();

        self::storeListCacheEnabled(true);

        self::assertNull($this->store()->findPage(self::READER_ID, self::PAGE_KEY));
    }

    public function testSavingWithoutAChangeFlushesNothing(): void
    {
        $this->storePage();

        self::storeListCacheEnabled(true);

        self::assertSame('page', $this->store()->findPage(self::READER_ID, self::PAGE_KEY));
    }

    private function storePage(): void
    {
        $store = $this->store();
        self::assertTrue($store->savePageIfGeneration(
            self::READER_ID,
            self::PAGE_KEY,
            'page',
            $store->readGeneration(self::READER_ID),
        ));
    }
}
