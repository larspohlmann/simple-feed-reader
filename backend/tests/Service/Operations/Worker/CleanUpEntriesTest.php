<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Entity\Feed;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunner;
use App\Service\Operations\Worker\CleanUpEntries;
use App\Tests\DbTestCase;
use Symfony\Component\Lock\LockFactory;

/** An orphaned feed stands in for the housekeeping as a whole; RefreshHousekeepingTest pins each step. */
final class CleanUpEntriesTest extends DbTestCase
{
    public function testFiringWithNothingToCleanUpReportsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, $this->task()->__invoke());
    }

    public function testFiringReclaimsAnOrphanedFeedAndReportsTheWork(): void
    {
        $orphanId = $this->orphanedFeedId();

        self::assertSame(RunVerdict::Worked, $this->task()->__invoke());

        $this->entityManager->clear();
        self::assertNull($this->entityManager->getRepository(Feed::class)->find($orphanId));
    }

    public function testFiringWhileARefreshHoldsTheLockDoesNothing(): void
    {
        $orphanId = $this->orphanedFeedId();
        $lock = $this->lockFactory()->createLock(RefreshRunner::LOCK_NAME);
        self::assertTrue($lock->acquire());

        try {
            self::assertSame(RunVerdict::NothingDue, $this->task()->__invoke());
        } finally {
            $lock->release();
        }

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->getRepository(Feed::class)->find($orphanId));
    }

    private function orphanedFeedId(): int
    {
        $orphan = new Feed('https://orphan.example.com/rss');
        $this->entityManager->persist($orphan);
        $this->entityManager->flush();

        return $orphan->requireId();
    }

    private function lockFactory(): LockFactory
    {
        /** @var LockFactory $lockFactory */
        $lockFactory = self::getContainer()->get(LockFactory::class);

        return $lockFactory;
    }

    private function task(): CleanUpEntries
    {
        /** @var CleanUpEntries $task */
        $task = self::getContainer()->get(CleanUpEntries::class);

        return $task;
    }
}
