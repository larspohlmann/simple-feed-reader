<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Service\Curation\Trending\Exception\TrendingBuildBusyException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/** One build or day tick at a time per user across both windows: overlapping in-place updates collide. */
final readonly class TrendingBuildLock
{
    private const string LOCK_NAME_PREFIX = 'trending-build-';

    private const float LOCK_TTL_SECONDS = 600.0;

    public function __construct(private LockFactory $lockFactory)
    {
    }

    public static function buildName(int $userId): string
    {
        return self::LOCK_NAME_PREFIX . $userId;
    }

    /**
     * Runs the work under the user's lock; the work calls the refresher it is handed before it writes.
     *
     * @template TResult
     *
     * @param \Closure(\Closure(): void): TResult $work
     *
     * @return TResult
     *
     * @throws TrendingBuildBusyException while another build or tick holds the lock, or once the work lost it
     */
    public function run(int $userId, \Closure $work): mixed
    {
        $lock = $this->lockFactory->createLock(self::buildName($userId), self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            throw new TrendingBuildBusyException();
        }

        try {
            return $work(static fn () => self::refresh($lock));
        } finally {
            $lock->release();
        }
    }

    private static function refresh(LockInterface $lock): void
    {
        try {
            $lock->refresh();
        } catch (LockExceptionInterface $exception) {
            throw new TrendingBuildBusyException(previous: $exception);
        }
    }
}
