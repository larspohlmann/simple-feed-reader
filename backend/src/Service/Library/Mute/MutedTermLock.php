<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use Symfony\Component\Lock\LockFactory;

/**
 * A backfill slice and a change of the term's feeds take turns. No row lock: an arriving post's muted_entry insert
 * needs the term's row, so the two would deadlock.
 */
final readonly class MutedTermLock
{
    private const string LOCK_NAME_PREFIX = 'muted-term-';

    private const float LOCK_TTL_SECONDS = 30.0;

    public function __construct(private LockFactory $lockFactory)
    {
    }

    public static function buildName(int $termId): string
    {
        return self::LOCK_NAME_PREFIX . $termId;
    }

    /**
     * @template TResult
     *
     * @param \Closure(): TResult $work
     *
     * @return TResult
     */
    public function run(int $termId, \Closure $work): mixed
    {
        $lock = $this->lockFactory->createLock(self::buildName($termId), self::LOCK_TTL_SECONDS);
        $lock->acquire(true);

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }
}
