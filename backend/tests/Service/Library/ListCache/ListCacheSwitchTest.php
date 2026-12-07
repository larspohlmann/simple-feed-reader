<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Tests\Support\ListCache\SwitchesListCache;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ListCacheSwitchTest extends KernelTestCase
{
    use SwitchesListCache;

    public function testOffWithoutRedis(): void
    {
        self::storeListCacheEnabled(true);
        $switch = self::buildListCacheSwitch('');

        self::assertFalse($switch->isAvailable());
        self::assertFalse($switch->isOn());
    }

    public function testFollowsTheSettingWithRedis(): void
    {
        $switch = self::buildListCacheSwitch('redis://127.0.0.1:1');
        self::assertTrue($switch->isAvailable());

        self::storeListCacheEnabled(true);
        self::assertTrue($switch->isOn());

        self::storeListCacheEnabled(false);
        self::assertFalse($switch->isOn());
    }
}
