<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * A backfill slice and a change of the term's feeds take turns. No row lock: an arriving post's muted_entry insert
 * needs the term's row, so the two would deadlock. A change announces itself first: a waiting lock only polls, so a
 * sweep that takes the term again right after each slice would keep it waiting.
 */
final readonly class MutedTermLock
{
    private const string TERM_PREFIX = 'muted-term-';

    private const string ANNOUNCEMENT_PREFIX = 'muted-term-change-';

    private const float LOCK_TTL_SECONDS = 30.0;

    public function __construct(private LockFactory $lockFactory)
    {
    }

    public static function buildName(int $termId): string
    {
        return self::TERM_PREFIX . $termId;
    }

    public static function buildAnnouncementName(int $termId): string
    {
        return self::ANNOUNCEMENT_PREFIX . $termId;
    }

    /**
     * Waits for the slice that is running, at most one.
     *
     * @template TResult
     *
     * @param \Closure(): TResult $work
     *
     * @return TResult
     */
    public function runChange(int $termId, \Closure $work): mixed
    {
        return $this->runUnderLock(
            self::buildAnnouncementName($termId),
            fn (): mixed => $this->runUnderLock(self::buildName($termId), $work),
        );
    }

    /**
     * @template TResult
     *
     * @param \Closure(): TResult $work
     *
     * @return TResult|null null when it gave way to a change, or to a slice in another process
     */
    public function runSlice(int $termId, \Closure $work): mixed
    {
        $termLock = $this->acquireUnlessAnnounced($termId);
        if (null === $termLock) {
            return null;
        }

        try {
            return $work();
        } finally {
            $termLock->release();
        }
    }

    /**
     * @template TResult
     *
     * @param \Closure(): TResult $work
     *
     * @return TResult
     */
    private function runUnderLock(string $name, \Closure $work): mixed
    {
        $lock = $this->createLock($name);
        $lock->acquire(true);

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /** The term's lock, taken while no change is announced; the announcement is free again on return. */
    private function acquireUnlessAnnounced(int $termId): ?LockInterface
    {
        $announcement = $this->createLock(self::buildAnnouncementName($termId));
        if (!$announcement->acquire()) {
            return null;
        }

        try {
            $termLock = $this->createLock(self::buildName($termId));

            return $termLock->acquire() ? $termLock : null;
        } finally {
            $announcement->release();
        }
    }

    private function createLock(string $name): LockInterface
    {
        return $this->lockFactory->createLock($name, self::LOCK_TTL_SECONDS);
    }
}
