<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Ingestion\Feed\FeedScheduler;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Social\Social\PrivateFeedKindByAddress;
use Symfony\Component\Clock\ClockInterface;

/** A FeedScheduler over an in-memory host throttle, or the given one: the one assembly the refresh tests share. */
final class FeedSchedulers
{
    public static function build(ClockInterface $clock, ?HostThrottle $hostThrottle = null): FeedScheduler
    {
        return new FeedScheduler(
            $clock,
            $hostThrottle ?? HostThrottles::build($clock),
            new PrivateFeedKindByAddress(),
        );
    }
}
