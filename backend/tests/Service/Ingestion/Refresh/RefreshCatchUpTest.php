<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh;

use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Ingestion\Refresh\Model\RefreshRequestModel;
use App\Service\Ingestion\Refresh\RefreshCatchUp;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('firstPassesWithNothingToCatchUp')]
    public function testAFirstPassWithNothingToCatchUpIsTheWholeRefresh(
        RefreshReportModel $pass,
        string $deadline,
    ): void {
        $runner = new FakeRefreshRunner($pass);
        $this->entityManager->expects($this->never())->method('clear');

        $report = $this->runUntil($runner, $deadline);

        self::assertCount(1, $runner->requests);
        self::assertSame($pass, $report);
    }

    /** @return iterable<string, array{RefreshReportModel, string}> */
    public static function firstPassesWithNothingToCatchUp(): iterable
    {
        yield 'completed' => [self::completed(), '+75 seconds'];
        yield 'completed, past the deadline' => [self::completed(), '-1 second'];
        yield 'aborted' => [RefreshReportModel::aborted(50, 10, 0, 0, 0, 40), '+75 seconds'];
        yield 'busy' => [RefreshReportModel::busy(), '+75 seconds'];
    }

    public function testFurtherPassesRunWithoutPruningWhileFeedsStayDue(): void
    {
        $runner = new FakeRefreshRunner(self::partial(), self::partial(), self::completed());
        $this->entityManager->expects($this->exactly(2))->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertSame(
            [[true, self::PASS_BUDGET], [false, self::PASS_BUDGET], [false, self::PASS_BUDGET]],
            array_map(
                static fn (RefreshRequestModel $request): array => [$request->prune, $request->budgetSeconds],
                $runner->requests,
            ),
        );
        self::assertSame(110, $report->fetched);
        self::assertSame(RefreshReportModel::STATUS_COMPLETED, $report->status);
    }

    public function testAFurtherPassMustFitWholeBeforeTheDeadline(): void
    {
        $runner = new FakeRefreshRunner(self::partial());
        $this->entityManager->expects($this->never())->method('clear');

        $report = $this->runUntil($runner, '+19 seconds');

        self::assertCount(1, $runner->requests);
        self::assertSame(RefreshReportModel::STATUS_PARTIAL, $report->status);
        self::assertSame(60, $report->remaining);
    }

    public function testAFurtherPassThatEndsOnTheDeadlineStillRuns(): void
    {
        $runner = new FakeRefreshRunner(self::partial(), self::completed());
        $this->entityManager->expects($this->once())->method('clear');

        $this->runUntil($runner, '+20 seconds');

        self::assertCount(2, $runner->requests);
    }

    public function testAPassThatHandledNothingEndsTheCatchUp(): void
    {
        $runner = new FakeRefreshRunner(self::partial(), self::partial(0));
        $this->entityManager->expects($this->once())->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(2, $runner->requests);
        self::assertSame(60, $report->remaining);
    }

    public function testABusyLaterPassLeavesTheEarlierWorkStanding(): void
    {
        $first = self::partial();
        $runner = new FakeRefreshRunner($first, RefreshReportModel::busy());
        $this->entityManager->expects($this->once())->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(2, $runner->requests);
        self::assertEquals($first, $report);
    }

    public function testAnAbortedLaterPassAbortsTheRefresh(): void
    {
        $runner = new FakeRefreshRunner(self::partial(), RefreshReportModel::aborted(50, 10, 0, 0, 0, 40));
        $this->entityManager->expects($this->once())->method('clear');

        $report = $this->runUntil($runner, '+75 seconds');

        self::assertCount(2, $runner->requests);
        self::assertTrue($report->isAborted());
        self::assertSame(60, $report->fetched);
    }

    private function runUntil(FakeRefreshRunner $runner, string $deadline): RefreshReportModel
    {
        $catchUp = new RefreshCatchUp($runner, $this->entityManager, $this->clock);

        return $catchUp->runUntil($this->clock->now()->modify($deadline), self::PASS_BUDGET);
    }

    private static function partial(int $handled = 50): RefreshReportModel
    {
        return RefreshReportModel::finished(50, $handled, 0, 0, 0, 0, 60, 0);
    }

    private static function completed(): RefreshReportModel
    {
        return RefreshReportModel::finished(10, 10, 0, 0, 0, 0, 0, 0);
    }
}
