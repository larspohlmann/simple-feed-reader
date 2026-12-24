<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * A backfill slice and a change of the rule's feeds take turns. No row lock: an arriving post's muted_entry insert
 * needs the rule's row, so the two would deadlock. A change announces itself first: a waiting lock only polls, so a
 * sweep that takes the rule again right after each slice would keep it waiting.
 */
final readonly class RuleLock
{
    private const string RULE_PREFIX = 'rule-';

    private const string ANNOUNCEMENT_PREFIX = 'rule-change-';

    private const float LOCK_TTL_SECONDS = 30.0;

    public function __construct(private LockFactory $lockFactory)
    {
    }

    public static function buildName(int $ruleId): string
    {
        return self::RULE_PREFIX . $ruleId;
    }

    public static function buildAnnouncementName(int $ruleId): string
    {
        return self::ANNOUNCEMENT_PREFIX . $ruleId;
    }

    /**
     * Waits for a running slice.
     *
     * @template TResult
     *
     * @param \Closure(): TResult $work
     *
     * @return TResult
     */
    public function runChange(int $ruleId, \Closure $work): mixed
    {
        return $this->runUnderLock(
            self::buildAnnouncementName($ruleId),
            fn (): mixed => $this->runUnderLock(self::buildName($ruleId), $work),
        );
    }

    /**
     * @template TResult
     *
     * @param \Closure(): TResult $work
     *
     * @return TResult|null null when it gave way to a change, or to a slice in another process
     */
    public function runSlice(int $ruleId, \Closure $work): mixed
    {
        $ruleLock = $this->acquireUnlessAnnounced($ruleId);
        if (null === $ruleLock) {
            return null;
        }

        try {
            return $work();
        } finally {
            $ruleLock->release();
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

    /** The rule's lock, taken while no change is announced; the announcement is free again on return. */
    private function acquireUnlessAnnounced(int $ruleId): ?LockInterface
    {
        $announcement = $this->createLock(self::buildAnnouncementName($ruleId));
        if (!$announcement->acquire()) {
            return null;
        }

        try {
            $ruleLock = $this->createLock(self::buildName($ruleId));

            return $ruleLock->acquire() ? $ruleLock : null;
        } finally {
            $announcement->release();
        }
    }

    private function createLock(string $name): LockInterface
    {
        return $this->lockFactory->createLock($name, self::LOCK_TTL_SECONDS);
    }
}
