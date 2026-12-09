<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Enum\ListCacheStore;
use App\Service\Library\ListCache\Model\StoredListPageModel;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\CacheClearer\CacheClearerInterface;

final class ListCacheClearerWiringTest extends KernelTestCase
{
    use ReadsListCacheServices;
    use SwitchesListCache;

    private const string PAGE_KEY = 'v=all;s=;t=;g=;n=|desc';

    public function testCacheClearDropsEveryPage(): void
    {
        self::switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $now = new \DateTimeImmutable('2026-12-09T10:00:00Z');
        $this->store()->savePage(3, self::PAGE_KEY, new StoredListPageModel('page', 0, $now, $now));
        $cacheClearer = self::getContainer()->get('cache_clearer');
        self::assertInstanceOf(CacheClearerInterface::class, $cacheClearer);

        $cacheClearer->clear(sys_get_temp_dir());

        self::assertNull($this->store()->findPage(3, self::PAGE_KEY));
    }
}
