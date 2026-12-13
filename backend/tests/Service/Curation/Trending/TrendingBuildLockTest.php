<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Service\Curation\Trending\Exception\TrendingBuildBusyException;
use App\Service\Curation\Trending\TrendingBuildLock;
use App\Tests\Support\CountingLockStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class TrendingBuildLockTest extends TestCase
{
    private const int USER_ID = 7;

    public function testTheWorkRunsUnderTheUsersLockAndItsResultIsReturned(): void
    {
        $locks = new LockFactory(new InMemoryStore());

        $takenByOther = new TrendingBuildLock($locks)->run(
            self::USER_ID,
            static fn (): bool => $locks->createLock(TrendingBuildLock::buildName(self::USER_ID))->acquire(),
        );

        self::assertFalse($takenByOther);
    }

    public function testWorkWhileAnotherHoldsTheLockIsRefusedAsBusy(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $running = $locks->createLock(TrendingBuildLock::buildName(self::USER_ID));
        $running->acquire();
        $ran = false;

        try {
            new TrendingBuildLock($locks)->run(self::USER_ID, static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('work overlapping a held lock must not run');
        } catch (TrendingBuildBusyException) {
        }

        self::assertFalse($ran);
    }

    public function testAnotherUsersLockDoesNotBlock(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $locks->createLock(TrendingBuildLock::buildName(self::USER_ID + 1))->acquire();

        self::assertSame(1, new TrendingBuildLock($locks)->run(self::USER_ID, static fn (): int => 1));
    }

    public function testTheLockIsReleasedWhenTheWorkThrows(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $buildLock = new TrendingBuildLock($locks);

        try {
            $buildLock->run(self::USER_ID, static function (): never {
                throw new \RuntimeException('Simulated failure.');
            });
        } catch (\RuntimeException) {
        }

        self::assertSame(2, $buildLock->run(self::USER_ID, static fn (): int => 2));
    }

    public function testARefreshAfterTheLockWasLostReportsBusy(): void
    {
        $buildLock = new TrendingBuildLock(new LockFactory(new CountingLockStore(lockLost: true)));

        try {
            $buildLock->run(self::USER_ID, static function (\Closure $refreshLock): void {
                $refreshLock();
            });
            self::fail('a lost lock must surface as busy');
        } catch (TrendingBuildBusyException $busy) {
            self::assertInstanceOf(LockConflictedException::class, $busy->getPrevious());
        }
    }
}
