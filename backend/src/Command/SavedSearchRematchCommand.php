<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\SavedSearchRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The rebuild path for saved_search_entry: after a search-engine reindex has settled, or whenever the table is
 * suspect. Rows are never removed; the re-walk only adds what the matcher finds missing.
 */
#[AsCommand(
    name: 'app:saved-search:rematch',
    description: 'Start every saved search over at membership mark 0, so the sweep re-matches the whole history.',
)]
final class SavedSearchRematchCommand
{
    public function __construct(private readonly SavedSearchRepository $savedSearches)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $reset = $this->savedSearches->resetAllMarks();
        $io->success(\sprintf(
            '%d saved-search membership marks reset; the next sweep re-matches every entry.',
            $reset,
        ));

        return Command::SUCCESS;
    }
}
