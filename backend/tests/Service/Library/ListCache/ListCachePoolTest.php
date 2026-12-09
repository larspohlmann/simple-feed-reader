<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Enum\ListCacheStore;
use App\Service\Library\ListCache\ListCachePool;
use App\Service\Operations\Redis\Exception\RedisNotConfiguredException;
use App\Tests\Support\ListCache\ListCacheTestPrefix;
use App\Tests\Support\ListCache\SwitchesListCache;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class ListCachePoolTest extends KernelTestCase
{
    use SwitchesListCache;

    private const string UNREACHABLE_REDIS = 'redis://127.0.0.1:1';

    public function testOffFindsNoItem(): void
    {
        self::storeListCacheStore(ListCacheStore::Off);
        $pool = $this->requirePool();

        self::assertNull($pool->readItem('x'));
        self::assertFalse($pool->isAvailable());
    }

    public function testFilesystemSavesAndFindsAnItem(): void
    {
        self::storeListCacheStore(ListCacheStore::Filesystem);
        $pool = $this->requirePool();
        $pool->clearStore(ListCacheStore::Filesystem);
        $key = ListCacheTestPrefix::build() . 'probe';

        $item = $pool->readItem($key);
        self::assertNotNull($item);
        self::assertFalse($item->isHit());
        self::assertTrue($pool->saveItem($item->set('v')));

        $fresh = $pool->readItem($key);
        self::assertNotNull($fresh);
        self::assertTrue($fresh->isHit());
        self::assertSame('v', $fresh->get());

        $pool->deleteItems([$key]);
        self::assertFalse($pool->readItem($key)?->isHit());
    }

    public function testAnUnreachableRedisIsTriedOnceAndThenSkipped(): void
    {
        $attempts = 0;
        $pool = $this->buildPool(
            ListCacheStore::Redis,
            [
                'redis' => static function () use (&$attempts): never {
                    ++$attempts;

                    throw new InvalidArgumentException('Redis connection failed');
                },
            ],
        );

        self::assertNull($pool->readItem('x'));
        self::assertNull($pool->readItem('x'));
        self::assertSame(1, $attempts);
        self::assertFalse($pool->isAvailable());

        $pool->reset();
        self::assertNull($pool->readItem('x'));
        self::assertSame(2, $attempts);
    }

    public function testARealButUnreachableRedisIsProbedOnceAndThenSkipped(): void
    {
        $builds = 0;
        $connection = RedisAdapter::createConnection(self::UNREACHABLE_REDIS, ['lazy' => true]);
        $pool = $this->buildPool(ListCacheStore::Redis, [
            'redis' => static function () use (&$builds, $connection): AdapterInterface {
                ++$builds;

                return new RedisAdapter($connection);
            },
            'redis_connection' => static fn (): object => $connection,
        ]);

        self::assertNull($pool->readItem('x'));
        self::assertNull($pool->readItem('x'));
        self::assertFalse($pool->isAvailable());
        self::assertSame(1, $builds);
    }

    public function testAFailedSaveMarksTheStoreDown(): void
    {
        $filesystem = self::createStub(AdapterInterface::class);
        $filesystem->method('getItem')->willReturn(new CacheItem());
        $filesystem->method('save')->willReturn(false);
        $pool = $this->buildPool(
            ListCacheStore::Filesystem,
            ['filesystem' => static fn (): AdapterInterface => $filesystem],
        );
        $item = $pool->readItem('x');
        self::assertNotNull($item);

        self::assertFalse($pool->saveItem($item));
        self::assertNull($pool->readItem('x'));
    }

    public function testClearingOneStoreLeavesForeignKeysAlone(): void
    {
        self::storeListCacheStore(ListCacheStore::Filesystem);
        $pool = $this->requirePool();
        $prefixed = ListCacheTestPrefix::build() . 'a';
        $this->saveValue($pool, $prefixed);
        $this->saveValue($pool, 'other.b');

        $pool->clearStore(ListCacheStore::Filesystem);

        self::assertFalse($pool->readItem($prefixed)?->isHit());
        self::assertTrue($pool->readItem('other.b')?->isHit());
        $pool->deleteItems(['other.b']);
    }

    public function testSwitchingFromAStoredButUnconfiguredRedisToFilesystemDoesNotThrow(): void
    {
        self::storeListCacheStore(ListCacheStore::Redis);
        $redisBuilds = 0;
        $pool = new ListCachePool(
            self::buildListCacheStores(''),
            new ServiceLocator([
                'redis' => static function () use (&$redisBuilds): never {
                    ++$redisBuilds;

                    throw new RedisNotConfiguredException('Redis is not configured.');
                },
                'filesystem' => static fn (): AdapterInterface => self::createStub(AdapterInterface::class),
            ]),
            new NullLogger(),
            ListCacheTestPrefix::build(),
        );

        $pool->clearStore(ListCacheStore::Redis);
        self::storeListCacheStore(ListCacheStore::Filesystem);

        self::assertSame(0, $redisBuilds);
        self::assertTrue($pool->isAvailable());
    }

    private function saveValue(ListCachePool $pool, string $key): void
    {
        $item = $pool->readItem($key);
        self::assertNotNull($item);
        self::assertTrue($pool->saveItem($item->set('v')));
    }

    private function requirePool(): ListCachePool
    {
        $pool = self::getContainer()->get(ListCachePool::class);
        self::assertInstanceOf(ListCachePool::class, $pool);

        return $pool;
    }

    /**
     * @param array<string, callable(): mixed> $factories
     */
    private function buildPool(ListCacheStore $active, array $factories): ListCachePool
    {
        self::storeListCacheStore($active);

        return new ListCachePool(
            self::buildListCacheStores(self::UNREACHABLE_REDIS),
            new ServiceLocator($factories),
            new NullLogger(),
            ListCacheTestPrefix::build(),
        );
    }
}
