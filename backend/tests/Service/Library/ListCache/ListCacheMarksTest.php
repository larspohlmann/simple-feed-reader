<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Enum\ListCacheStore;
use App\Service\Library\ListCache\ListCacheKeys;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListCachePool;
use App\Service\Library\ListCache\ListCacheStores;
use App\Tests\Support\ListCache\ListCacheTestPrefix;
use App\Tests\Support\ListCache\SwitchesListCache;
use Psr\Cache\CacheItemInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class ListCacheMarksTest extends KernelTestCase
{
    use SwitchesListCache;

    public function testMarkingReadersAlreadyDirtyWritesNothing(): void
    {
        $filesystem = new class () extends ArrayAdapter {
            public int $saves = 0;

            public function save(CacheItemInterface $item): bool
            {
                ++$this->saves;

                return parent::save($item);
            }
        };
        $marks = $this->buildMarksOn($filesystem);

        $marks->markUsersDirty([1, 2]);
        $marks->markUsersDirty([2, 1]);
        $marks->markUserDirty(1);
        self::assertSame(1, $filesystem->saves);

        $marks->markUserDirty(3);
        self::assertSame(2, $filesystem->saves);
    }

    private function buildMarksOn(AdapterInterface $filesystem): ListCacheMarks
    {
        self::storeListCacheStore(ListCacheStore::Filesystem);
        $stores = self::getContainer()->get(ListCacheStores::class);
        self::assertInstanceOf(ListCacheStores::class, $stores);
        $keys = new ListCacheKeys(ListCacheTestPrefix::build(), 'test');
        $pool = new ListCachePool(
            $stores,
            $keys,
            new ServiceLocator(['filesystem' => static fn (): AdapterInterface => $filesystem]),
            new NullLogger(),
        );

        return new ListCacheMarks($pool, $keys);
    }
}
