<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Entity\InstanceSettingsUpdate;
use App\Service\Library\ListCache\ListCacheSwitch;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Settings\InstanceSettings;

/** Turns the list cache on or off through the real instance setting, for a KernelTestCase. */
trait SwitchesListCache
{
    protected static function storeListCacheEnabled(bool $enabled): void
    {
        self::instanceSettings()->update(new InstanceSettingsUpdate(
            requireEmailConfirmation: true,
            requireApproval: true,
            publicBaseUrl: null,
            passkeyRpId: null,
            passkeyRpName: null,
            listCacheEnabled: $enabled,
        ));
    }

    protected static function buildListCacheSwitch(string $redisUrl): ListCacheSwitch
    {
        return new ListCacheSwitch(new RedisConnectionFactory($redisUrl), self::instanceSettings());
    }

    protected static function instanceSettings(): InstanceSettings
    {
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);

        return $settings;
    }
}
