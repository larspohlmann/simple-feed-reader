<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh;

use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Ingestion\Refresh\RefreshCatchUp;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class RefreshCatchUpTest extends TestCase
{
    private const int PASS_BUDGET = 20;

    private MockClock $clock;

    private EntityManagerInterface&MockObject $entityManager;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-29 12:00:00', 'UTC');
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
    }

    public function testOneCompletedPassIsTheWholeRefresh(): void
    {
        $pass = $this->completed();
        $runner = new FakeRefreshRunner($pass);
        $this->entityManager->expects($this->never())->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(1, $runner->requests);
        self::assertTrue($runner->requests[0]->prune);
        self::assertSame(self::PASS_BUDGET, $runner->requests[0]->budgetSeconds);
        self::assertSame($pass, $report);
    }

    public function testFurtherPassesRunWhileFeedsStayDue(): void
    {
        $runner = new FakeRefreshRunner($this->partial(), $this->partial(), $this->completed());
        $this->entityManager->expects($this->exactly(2))->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(3, $runner->requests);
        self::assertSame(110, $report->fetched);
        self::assertSame(RefreshReportModel::STATUS_COMPLETED, $report->status);
    }

    public function testOnlyTheFirstPassPrunes(): void
    {
        $runner = new FakeRefreshRunner($this->partial(), $this->completed());
        $this->entityManager->expects($this->once())->method('clear');

        $this->runUntil($runner, '+75 seconds');

        self::assertTrue($runner->requests[0]->prune);
        self::assertFalse($runner->requests[1]->prune);
    }

    public function testAFurtherPassMustFitWholeBeforeTheDeadline(): void
    {
        $runner = new FakeRefreshRunner($this->partial());
        $this->entityManager->expects($this->never())->method('clear');

        $report = $this->runUntil($runner, '+19 seconds');

        self::assertCount(1, $runner->requests);
        self::assertSame(RefreshReportModel::STATUS_PARTIAL, $report->status);
        self::assertSame(60, $report->remaining);
    }

    public function testAFurtherPassThatEndsOnTheDeadlineStillRuns(): void
    {
        $runner = new FakeRefreshRunner($this->partial(), $this->completed());
        $this->entityManager->expects($this->once())->method('clear');

        $this->runUntil($runner, '+20 seconds');

        self::assertCount(2, $runner->requests);
    }

    public function testTheFirstPassRunsEvenPastTheDeadline(): void
    {
        $runner = new FakeRefreshRunner($this->completed());
        $this->entityManager->expects($this->never())->method('clear');

        $this->runUntil($runner, '-1 second');

        self::assertCount(1, $runner->requests);
    }

    public function testAPassThatHandledNothingEndsTheCatchUp(): void
    {
        $runner = new FakeRefreshRunner($this->partial(), $this->partial(0, 60));
        $this->entityManager->expects($this->once())->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(2, $runner->requests);
        self::assertSame(60, $report->remaining);
    }

    public function testABusyLaterPassLeavesTheEarlierWorkStanding(): void
    {
        $first = $this->partial();
        $runner = new FakeRefreshRunner($first, RefreshReportModel::busy());
        $this->entityManager->expects($this->once())->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(2, $runner->requests);
        self::assertEquals($first, $report);
    }

    public function testAnAbortedLaterPassAbortsTheRefresh(): void
    {
        $runner = new FakeRefreshRunner($this->partial(), RefreshReportModel::aborted(50, 10, 0, 0, 0, 40));
        $this->entityManager->expects($this->once())->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(2, $runner->requests);
        self::assertTrue($report->isAborted());
        self::assertSame(60, $report->fetched);
    }

    public function testAnAbortedFirstPassIsTheWholeRefresh(): void
    {
        $runner = new FakeRefreshRunner(RefreshReportModel::aborted(50, 10, 0, 0, 0, 40));
        $this->entityManager->expects($this->never())->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(1, $runner->requests);
        self::assertTrue($report->isAborted());
    }

    public function testABusyFirstPassIsTheWholeRefresh(): void
    {
        $runner = new FakeRefreshRunner(RefreshReportModel::busy());
        $this->entityManager->expects($this->never())->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(1, $runner->requests);
        self::assertEquals(RefreshReportModel::busy(), $report);
    }

    private function runUntil(FakeRefreshRunner $runner, string $deadline): RefreshReportModel
    {
        $catchUp = new RefreshCatchUp($runner, $this->entityManager, $this->clock);

        return $catchUp->runUntil($this->clock->now()->modify($deadline), self::PASS_BUDGET);
    }

    private function partial(int $handled = 50, int $remaining = 60): RefreshReportModel
    {
        return RefreshReportModel::finished(50, $handled, 0, 0, 0, 0, $remaining, 0);
    }

    private function completed(): RefreshReportModel
    {
        return RefreshReportModel::finished(10, 10, 0, 0, 0, 0, 0, 0);
    }
}
