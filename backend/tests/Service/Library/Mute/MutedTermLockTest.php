<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute;

use App\Service\Library\Mute\MutedTermLock;
use App\Tests\Support\SimulatedFailure;
use App\Tests\Support\TtlRecordingLockFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class MutedTermLockTest extends TestCase
{
    private const int TERM_ID = 7;

    public function testTheWorkRunsUnderTheTermsLockAndItsResultIsReturned(): void
    {
        $locks = new LockFactory(new InMemoryStore());

        $takenByOther = new MutedTermLock($locks)->run(self::TERM_ID, $this->takeTheLock($locks));

        self::assertFalse($takenByOther);
    }

    public function testTheWorkWaitsForTheHolderAndThenHoldsTheLock(): void
    {
        $locks = new LockFactory(new class () extends InMemoryStore {
            private bool $isHeldByOther = true;

            public function save(Key $key): void
            {
                if ($this->isHeldByOther) {
                    $this->isHeldByOther = false;

                    throw new LockConflictedException();
                }
                parent::save($key);
            }
        });

        $takenByOther = new MutedTermLock($locks)->run(self::TERM_ID, $this->takeTheLock($locks));

        self::assertFalse($takenByOther);
    }

    public function testAnotherTermsLockStaysFree(): void
    {
        $locks = new LockFactory(new InMemoryStore());

        $takenByOther = new MutedTermLock($locks)->run(
            self::TERM_ID,
            static fn (): bool => $locks->createLock(MutedTermLock::buildName(self::TERM_ID + 1))->acquire(),
        );

        self::assertTrue($takenByOther);
    }

    public function testTheLockIsReleasedWhenTheWorkThrows(): void
    {
        // It keeps the lock it hands out: a lock nobody holds any more releases itself, whatever run() does.
        $locks = new TtlRecordingLockFactory(new InMemoryStore());

        try {
            new MutedTermLock($locks)->run(self::TERM_ID, static function (): never {
                throw new SimulatedFailure();
            });
        } catch (SimulatedFailure) {
        }

        self::assertTrue($this->takeTheLock($locks)());
    }

    /** @return \Closure(): bool */
    private function takeTheLock(LockFactory $locks): \Closure
    {
        return static fn (): bool => $locks->createLock(MutedTermLock::buildName(self::TERM_ID))->acquire();
    }
}
