<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule;

use App\Service\Library\Rule\RuleLock;
use App\Tests\Support\SimulatedFailure;
use App\Tests\Support\TtlRecordingLockFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class RuleLockTest extends TestCase
{
    private const int RULE_ID = 7;

    private const array FREE = ['term' => false, 'announcement' => false];

    public function testAChangeIsAnnouncedWhileItWaitsForASliceAndWhileItWorks(): void
    {
        $takenWhileWaiting = null;
        $locks = $this->locksBusyOnce(
            RuleLock::buildName(self::RULE_ID),
            static function (LockFactory $locks) use (&$takenWhileWaiting): void {
                $takenWhileWaiting = self::findTaken($locks);
            },
        );

        $takenAtWork = new RuleLock($locks)->runChange(
            self::RULE_ID,
            static fn (): array => self::findTaken($locks),
        );

        self::assertSame(['term' => false, 'announcement' => true], $takenWhileWaiting);
        self::assertSame(['term' => true, 'announcement' => true], $takenAtWork);
    }

    public function testAChangeWaitsForTheChangeBeforeIt(): void
    {
        $hasMetTheOther = false;
        $locks = $this->locksBusyOnce(
            RuleLock::buildAnnouncementName(self::RULE_ID),
            static function () use (&$hasMetTheOther): void {
                $hasMetTheOther = true;
            },
        );

        $takenAtWork = new RuleLock($locks)->runChange(
            self::RULE_ID,
            static function () use (&$hasMetTheOther, $locks): array {
                self::assertTrue($hasMetTheOther);

                return self::findTaken($locks);
            },
        );

        self::assertSame(['term' => true, 'announcement' => true], $takenAtWork);
    }

    public function testAChangeCanAnnounceItselfWhileASliceHoldsTheRule(): void
    {
        $locks = self::keepLocks(new InMemoryStore());

        $takenAtWork = new RuleLock($locks)->runSlice(
            self::RULE_ID,
            static fn (): array => self::findTaken($locks),
        );

        self::assertSame(['term' => true, 'announcement' => false], $takenAtWork);
    }

    /** @param \Closure(int): string $buildBusyName */
    #[DataProvider('locksASliceGivesWayTo')]
    public function testASliceGivesWayWithoutWaiting(\Closure $buildBusyName): void
    {
        $locks = $this->locksBusyOnce($buildBusyName(self::RULE_ID), static function (): void {
        });
        $hasRun = false;

        $result = new RuleLock($locks)->runSlice(self::RULE_ID, static function () use (&$hasRun): bool {
            return $hasRun = true;
        });

        self::assertNull($result);
        self::assertFalse($hasRun);
        self::assertSame(self::FREE, self::findTaken($locks));
    }

    /** @return iterable<string, array{\Closure(int): string}> */
    public static function locksASliceGivesWayTo(): iterable
    {
        yield 'an announced change' => [RuleLock::buildAnnouncementName(...)];
        yield 'a slice in another process' => [RuleLock::buildName(...)];
    }

    public function testAnotherRulesLocksStayFree(): void
    {
        $locks = new LockFactory(new InMemoryStore());

        $takenAtWork = new RuleLock($locks)->runChange(
            self::RULE_ID + 1,
            static fn (): array => self::findTaken($locks),
        );

        self::assertSame(self::FREE, $takenAtWork);
    }

    public function testAFailedChangeFreesBothLocks(): void
    {
        $locks = self::keepLocks(new InMemoryStore());

        try {
            new RuleLock($locks)->runChange(self::RULE_ID, self::failAtWork(...));
            self::fail('The work did not run.');
        } catch (SimulatedFailure) {
        }

        self::assertSame(self::FREE, self::findTaken($locks));
    }

    public function testAFailedSliceFreesBothLocks(): void
    {
        $locks = self::keepLocks(new InMemoryStore());

        try {
            new RuleLock($locks)->runSlice(self::RULE_ID, self::failAtWork(...));
            self::fail('The work did not run.');
        } catch (SimulatedFailure) {
        }

        self::assertSame(self::FREE, self::findTaken($locks));
    }

    private static function failAtWork(): bool
    {
        throw new SimulatedFailure();
    }

    /** @return array{term: bool, announcement: bool} */
    private static function findTaken(LockFactory $locks): array
    {
        return [
            'term' => self::isTaken($locks, RuleLock::buildName(self::RULE_ID)),
            'announcement' => self::isTaken($locks, RuleLock::buildAnnouncementName(self::RULE_ID)),
        ];
    }

    private static function isTaken(LockFactory $locks, string $name): bool
    {
        $lock = $locks->createLock($name);
        if (!$lock->acquire()) {
            return true;
        }
        $lock->release();

        return false;
    }

    /**
     * Another process holds the named lock at the first try and has let go of it at the second.
     *
     * @param \Closure(LockFactory): void $whileBusy
     */
    private function locksBusyOnce(string $busyName, \Closure $whileBusy): LockFactory
    {
        return self::keepLocks(new class ($busyName, $whileBusy) extends InMemoryStore {
            private bool $wasBusy = false;

            /** @param \Closure(LockFactory): void $whileBusy */
            public function __construct(private readonly string $busyName, private readonly \Closure $whileBusy)
            {
            }

            public function save(Key $key): void
            {
                if (!$this->wasBusy && (string) $key === $this->busyName) {
                    $this->wasBusy = true;
                    ($this->whileBusy)(new LockFactory($this));

                    throw new LockConflictedException();
                }
                parent::save($key);
            }
        });
    }

    /** A lock that nobody refers to any more releases itself and would hide a missing release. */
    private static function keepLocks(InMemoryStore $store): LockFactory
    {
        return new TtlRecordingLockFactory($store);
    }
}
