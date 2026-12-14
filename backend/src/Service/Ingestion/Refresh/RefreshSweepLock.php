<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh;

use App\Service\Ingestion\Refresh\Pass\SweepLockKeepalive;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/** The one global lock a sweep over every feed and the worker's entry cleanup take, so they take turns. */
final readonly class RefreshSweepLock
{
    private const string LOCK_NAME = 'feed-refresh';

    private const float LOCK_TTL_SECONDS = 60.0;

    public function __construct(
        private LockFactory $lockFactory,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** Null while another sweep or cleanup holds the lock. */
    public function acquire(int $deadline): ?SweepLockKeepalive
    {
        $lock = $this->lockFactory->createLock(self::LOCK_NAME, self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            return null;
        }

        return SweepLockKeepalive::holding($lock, $this->clock, $deadline, $this->logger);
    }
}
