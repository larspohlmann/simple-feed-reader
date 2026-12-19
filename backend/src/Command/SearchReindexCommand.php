<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\RebuildSearchIndex;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\SearchEngineCapability;
use App\Service\Library\Search\SearchIndexRebuild;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/** Unlike a search, a missing or failing engine exits non-zero. */
#[AsCommand(
    name: 'app:search:reindex',
    description: 'Rebuild the search index from the database',
)]
final readonly class SearchReindexCommand
{
    public function __construct(
        private SearchIndexRebuild $rebuild,
        private SearchEngineCapability $capability,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Queue the rebuild for the worker instead of running it here')]
        bool $inBackground = false,
    ): int {
        if (!$this->capability->isConfigured()) {
            $io->error('No search engine is configured (MEILISEARCH_URL is empty); there is nothing to rebuild.');

            return Command::FAILURE;
        }

        if ($inBackground) {
            $this->bus->dispatch(new RebuildSearchIndex());
            $io->success('The worker will rebuild the search index; search returns partial results until it finishes.');

            return Command::SUCCESS;
        }

        try {
            return $this->runInForeground($io);
        } catch (SearchEngineUnavailableException $exception) {
            $io->error(\sprintf('The search engine did not answer during the rebuild: %s', $exception->getMessage()));

            return Command::FAILURE;
        }
    }

    /**
     * @throws SearchEngineUnavailableException
     */
    private function runInForeground(SymfonyStyle $io): int
    {
        $outcome = $this->rebuild->rebuild(static function (int $indexed) use ($io): void {
            $io->writeln(\sprintf('  %d indexed', $indexed));
        });

        $io->success(\sprintf('Reindexed %d entries.', $outcome->indexedCount));
        $io->note(\sprintf(
            '%d saved-search membership marks reset; the sweep re-matches them against the rebuilt index.',
            $outcome->resetMarkCount,
        ));

        return Command::SUCCESS;
    }
}
