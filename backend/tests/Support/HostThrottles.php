<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Outbound\Fetch\HostThrottle;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;

/** A HostThrottle over an in-memory cache that expires by the test's own clock. */
final class HostThrottles
{
    public static function build(ClockInterface $clock): HostThrottle
    {
        return new HostThrottle(new ArrayAdapter(clock: $clock), $clock);
    }
}
