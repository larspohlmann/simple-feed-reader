<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Entity\InstanceSettingsUpdate;
use App\Service\Library\ListCache\ListCacheSwitch;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Settings\InstanceSettings;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ListCacheSwitchTest extends KernelTestCase
{
    private InstanceSettings $settings;

    protected function setUp(): void
    {
        self::bootKernel();
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);
        $this->settings = $settings;
    }

    public function testOffWithoutRedis(): void
    {
        $this->storeListCacheEnabled(true);
        $switch = new ListCacheSwitch(new RedisConnectionFactory(''), $this->settings);

        self::assertFalse($switch->isAvailable());
        self::assertFalse($switch->isOn());
    }

    public function testFollowsTheSettingWithRedis(): void
    {
        $switch = new ListCacheSwitch(new RedisConnectionFactory('redis://127.0.0.1:1'), $this->settings);
        self::assertTrue($switch->isAvailable());

        $this->storeListCacheEnabled(true);
        self::assertTrue($switch->isOn());

        $this->storeListCacheEnabled(false);
        self::assertFalse($switch->isOn());
    }

    private function storeListCacheEnabled(bool $enabled): void
    {
        $this->settings->update(new InstanceSettingsUpdate(
            requireEmailConfirmation: true,
            requireApproval: true,
            publicBaseUrl: null,
            passkeyRpId: null,
            passkeyRpName: null,
            listCacheEnabled: $enabled,
        ));
    }
}
