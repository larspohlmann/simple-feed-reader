<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;

final class DigestImagePoolWiringTest extends KernelTestCase
{
    public function testAStoredImageLivesNinetyDays(): void
    {
        $pool = self::getContainer()->get('digest.image.cache');
        self::assertInstanceOf(TraceableAdapter::class, $pool);
        $storage = $pool->getPool();
        self::assertInstanceOf(ArrayAdapter::class, $storage);

        $lifetime = new \ReflectionProperty($storage, 'defaultLifetime')->getValue($storage);

        self::assertSame(7776000, $lifetime);
    }
}
