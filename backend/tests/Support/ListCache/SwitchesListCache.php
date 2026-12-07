<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Entity\InstanceSettingsUpdate;
use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListCacheSwitch;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Settings\InstanceSettings;

trait SwitchesListCache
{
    protected static function storeListCacheEnabled(bool $enabled): void
    {
        $settings = self::instanceSettings();
        $settings->update(new InstanceSettingsUpdate(
            requireEmailConfirmation: $settings->requireEmailConfirmation(),
            requireApproval: $settings->requireApproval(),
            publicBaseUrl: $settings->getPublicBaseUrl(),
            passkeyRpId: $settings->getPasskeyRpId(),
            passkeyRpName: $settings->getPasskeyRpName(),
            passkeySignInEnabled: $settings->passkeySignInEnabled(),
            listCacheEnabled: $enabled,
        ));
    }

    protected static function buildListCacheSwitch(string $redisUrl): ListCacheSwitch
    {
        return new ListCacheSwitch(new RedisConnectionFactory($redisUrl), self::instanceSettings());
    }

    protected static function buildListPageStore(ListCacheConnection $connection, string $redisUrl): ListPageStore
    {
        return new ListPageStore($connection, self::buildListCacheSwitch($redisUrl));
    }

    protected static function instanceSettings(): InstanceSettings
    {
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);

        return $settings;
    }
}
