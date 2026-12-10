<?php

declare(strict_types=1);

namespace App\Command;

use App\Command\Input\RefreshFeedsInput;
use App\Service\Ingestion\Refresh\Model\RefreshRequestModel;
use App\Service\Ingestion\Refresh\Model\RefreshTarget\EveryFeedTargetModel;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunnerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * SSH-invoked manual and deploy-time refresh. Unattended refreshes go through
 * the maintenance endpoint instead: the production host has no crontab.
 */
#[AsCommand(name: 'app:feeds:refresh', description: 'Fetch due feeds and ingest new entries')]
final readonly class RefreshFeedsCommand
{
    /**
     * The host caps a run at 240 s and one feed can take ~120 s (5 redirect hops x 20 s), so a feed starting near the
     * budget still finishes, with room for the runner's margin and the pruning pass.
     */
    public const int DEFAULT_BUDGET_SECONDS = 120;

    public function __construct(private RefreshRunnerInterface $refreshRunner)
    {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] RefreshFeedsInput $input): int
    {
        if ($input->budget < 1) {
            $io->error('The --budget option must be a positive integer number of seconds.');

            return Command::INVALID;
        }

        $request = match (true) {
            $input->feed !== null => RefreshRequestModel::forFeed($input->feed, $input->budget),
            $input->user !== null => RefreshRequestModel::forUser(
                $input->user,
                new EveryFeedTargetModel(),
                $input->budget,
            ),
            default => $this->allDueRequest($input),
        };

        $report = $this->refreshRunner->run($request);

        if ($report->status === 'busy') {
            $io->warning('Another refresh run is already in progress.');

            return Command::SUCCESS;
        }

        foreach ($report->toLogContext() as $key => $value) {
            $io->writeln(sprintf('%-18s %s', $key, $value));
        }

        if ($report->status === 'aborted') {
            $io->error('The run aborted early: persistence failed. Unprocessed feeds remain due.');

            return Command::FAILURE;
        }

        if ($report->status === 'partial') {
            $io->note(sprintf('%d feed(s) still due — run again to continue.', $report->remaining));
        }

        return Command::SUCCESS;
    }

    private function allDueRequest(RefreshFeedsInput $input): RefreshRequestModel
    {
        $request = RefreshRequestModel::allDue($input->budget);
        if ($input->noPrune) {
            $request = $request->withoutPruning();
        }
        if ($input->force) {
            $request = $request->ignoringSchedule();
        }

        return $request;
    }
}
