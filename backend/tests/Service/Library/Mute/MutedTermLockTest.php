<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute;

use App\Service\Library\Mute\MutedTermLock;
use App\Tests\Support\SimulatedFailure;
use App\Tests\Support\TtlRecordingLockFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class MutedTermLockTest extends TestCase
{
    private const int TERM_ID = 7;

    private const array FREE = ['term' => false, 'announcement' => false];

    public function testAChangeIsAnnouncedWhileItWaitsForASliceAndWhileItWorks(): void
    {
        $takenWhileWaiting = null;
        $locks = $this->locksBusyOnce(
            MutedTermLock::buildName(self::TERM_ID),
            static function (LockFactory $locks) use (&$takenWhileWaiting): void {
                $takenWhileWaiting = self::findTaken($locks);
            },
        );

        $takenAtWork = new MutedTermLock($locks)->runChange(
            self::TERM_ID,
            static fn (): array => self::findTaken($locks),
        );

        self::assertSame(['term' => false, 'announcement' => true], $takenWhileWaiting);
        self::assertSame(['term' => true, 'announcement' => true], $takenAtWork);
    }

    public function testAChangeWaitsForTheChangeBeforeIt(): void
    {
        $hasMetTheOther = false;
        $locks = $this->locksBusyOnce(
            MutedTermLock::buildAnnouncementName(self::TERM_ID),
            static function () use (&$hasMetTheOther): void {
                $hasMetTheOther = true;
            },
        );

        $takenAtWork = new MutedTermLock($locks)->runChange(
            self::TERM_ID,
            static function () use (&$hasMetTheOther, $locks): array {
                self::assertTrue($hasMetTheOther);

                return self::findTaken($locks);
            },
        );

        self::assertSame(['term' => true, 'announcement' => true], $takenAtWork);
    }

    public function testAChangeCanAnnounceItselfWhileASliceHoldsTheTerm(): void
    {
        $locks = self::keepLocks(new InMemoryStore());

        $takenAtWork = new MutedTermLock($locks)->runSlice(
            self::TERM_ID,
            static fn (): array => self::findTaken($locks),
        );

        self::assertSame(['term' => true, 'announcement' => false], $takenAtWork);
    }

    /** @param \Closure(int): string $buildBusyName */
    #[DataProvider('locksASliceGivesWayTo')]
    public function testASliceGivesWayWithoutWaiting(\Closure $buildBusyName): void
    {
        $locks = $this->locksBusyOnce($buildBusyName(self::TERM_ID), static function (): void {
        });
        $hasRun = false;

        $result = new MutedTermLock($locks)->runSlice(self::TERM_ID, static function () use (&$hasRun): bool {
            return $hasRun = true;
        });

        self::assertNull($result);
        self::assertFalse($hasRun);
        self::assertSame(self::FREE, self::findTaken($locks));
    }

    /** @return iterable<string, array{\Closure(int): string}> */
    public static function locksASliceGivesWayTo(): iterable
    {
        yield 'an announced change' => [MutedTermLock::buildAnnouncementName(...)];
        yield 'a slice in another process' => [MutedTermLock::buildName(...)];
    }

    public function testAnotherTermsLocksStayFree(): void
    {
        $locks = new LockFactory(new InMemoryStore());

        $takenAtWork = new MutedTermLock($locks)->runChange(
            self::TERM_ID + 1,
            static fn (): array => self::findTaken($locks),
        );

        self::assertSame(self::FREE, $takenAtWork);
    }

    public function testAFailedChangeFreesBothLocks(): void
    {
        $locks = self::keepLocks(new InMemoryStore());

        try {
            new MutedTermLock($locks)->runChange(self::TERM_ID, self::failAtWork(...));
            self::fail('The work did not run.');
        } catch (SimulatedFailure) {
        }

        self::assertSame(self::FREE, self::findTaken($locks));
    }

    public function testAFailedSliceFreesBothLocks(): void
    {
        $locks = self::keepLocks(new InMemoryStore());

        try {
            new MutedTermLock($locks)->runSlice(self::TERM_ID, self::failAtWork(...));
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
            'term' => self::isTaken($locks, MutedTermLock::buildName(self::TERM_ID)),
            'announcement' => self::isTaken($locks, MutedTermLock::buildAnnouncementName(self::TERM_ID)),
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
