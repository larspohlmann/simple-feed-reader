<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\Input\RefreshFeedsInput;
use App\Command\RefreshFeedsCommand;
use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Ingestion\Refresh\Model\RefreshRequestModel;
use App\Service\Ingestion\Refresh\Model\RefreshTarget\EveryFeedTargetModel;
use App\Service\Ingestion\Refresh\Model\RefreshTarget\FeedTargetModel;
use App\Tests\Service\Ingestion\Refresh\FakeRefreshRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;

final class RefreshFeedsCommandRequestTest extends TestCase
{
    public function testAPlainRunPrunesAndRunsOnSchedule(): void
    {
        $request = $this->requestFor(['--budget' => '45']);

        self::assertSame(45, $request->budgetSeconds);
        self::assertTrue($request->prune);
        self::assertFalse($request->force);
    }

    public function testABudgetOfOneSecondIsAccepted(): void
    {
        self::assertSame(1, $this->requestFor(['--budget' => '1'])->budgetSeconds);
    }

    public function testNoPruneTurnsOnlyThePruningOff(): void
    {
        $request = $this->requestFor(['--budget' => '45', '--no-prune' => true]);

        self::assertFalse($request->prune);
        self::assertFalse($request->force);
    }

    public function testForceTurnsOnlyTheScheduleOff(): void
    {
        $request = $this->requestFor(['--budget' => '45', '--force' => true]);

        self::assertTrue($request->force);
        self::assertTrue($request->prune);
    }

    public function testAFeedOptionRefreshesThatFeedOnly(): void
    {
        $request = $this->requestFor(['--budget' => '45', '--feed' => '7']);

        self::assertEquals(new FeedTargetModel(7), $request->target);
        self::assertNull($request->userId);
    }

    public function testAUserOptionRefreshesThatUsersFeeds(): void
    {
        $request = $this->requestFor(['--budget' => '45', '--user' => '3']);

        self::assertSame(3, $request->userId);
        self::assertEquals(new EveryFeedTargetModel(), $request->target);
    }

    public function testAMalformedFeedIdIsRefusedInsteadOfRefreshingEveryDueFeed(): void
    {
        $runner = new FakeRefreshRunner(RefreshReportModel::busy());

        try {
            (new CommandTester(new RefreshFeedsCommand($runner)))->execute(['--budget' => '45', '--feed' => 'abc']);
            self::fail('A malformed --feed must be refused, not read as "every due feed".');
        } catch (InvalidOptionException) {
            self::assertSame([], $runner->requests);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function nonPositiveBudgets(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
    }

    #[DataProvider('nonPositiveBudgets')]
    public function testANonPositiveBudgetIsRefusedBeforeTheRunner(string $budget): void
    {
        $runner = new FakeRefreshRunner(RefreshReportModel::busy());
        $tester = new CommandTester(new RefreshFeedsCommand($runner));

        $status = $tester->execute(['--budget' => $budget]);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString(
            'The --budget option must be a positive integer number of seconds.',
            $tester->getDisplay(),
        );
        self::assertSame([], $runner->requests);
    }

    public function testItDeclaresTheFiveOptions(): void
    {
        $definition = (new Command(code: new RefreshFeedsCommand(new FakeRefreshRunner(RefreshReportModel::busy()))))
            ->getDefinition();

        self::assertSame(RefreshFeedsInput::DEFAULT_BUDGET_SECONDS, $definition->getOption('budget')->getDefault());
        self::assertFalse($definition->getOption('force')->acceptValue());
        self::assertFalse($definition->getOption('no-prune')->acceptValue());
        self::assertTrue($definition->getOption('feed')->acceptValue());
        self::assertTrue($definition->getOption('user')->acceptValue());
    }

    /** @param array<string, string|bool> $input */
    private function requestFor(array $input): RefreshRequestModel
    {
        $runner = new FakeRefreshRunner(RefreshReportModel::busy());
        (new CommandTester(new RefreshFeedsCommand($runner)))->execute($input);

        return $runner->requests[0] ?? self::fail('The command never asked for a refresh.');
    }
}
