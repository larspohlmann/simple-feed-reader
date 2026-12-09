<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Entity\InstanceSettingsUpdate;
use App\Enum\ListCacheStore;
use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListCacheStores;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Settings\InstanceSettings;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

trait SwitchesListCache
{
    protected static function storeListCacheStore(ListCacheStore $store): void
    {
        $settings = self::instanceSettings();
        $settings->update(new InstanceSettingsUpdate(
            requireEmailConfirmation: $settings->requireEmailConfirmation(),
            requireApproval: $settings->requireApproval(),
            publicBaseUrl: $settings->getPublicBaseUrl(),
            passkeyRpId: $settings->getPasskeyRpId(),
            passkeyRpName: $settings->getPasskeyRpName(),
            passkeySignInEnabled: $settings->passkeySignInEnabled(),
            listCacheStore: $store,
            debugAudience: $settings->debugAudience(),
        ));
    }

    protected static function buildListCacheStores(string $redisUrl): ListCacheStores
    {
        return new ListCacheStores(new RedisConnectionFactory($redisUrl), self::instanceSettings());
    }

    protected static function buildListPageStore(
        ListCacheConnection $connection,
        string $redisUrl,
        ClockInterface $clock = new MockClock('2026-12-07T10:00:00Z'),
    ): ListPageStore {
        return new ListPageStore($connection, self::buildListCacheStores($redisUrl), $clock);
    }

    protected static function instanceSettings(): InstanceSettings
    {
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);

        return $settings;
    }
}
