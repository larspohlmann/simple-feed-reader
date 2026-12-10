<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Sourcing\Catalog\CatalogUrlChecker;
use App\Service\Sourcing\Catalog\Model\BrokenCatalogUrlModel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reports the URLs in the shipped resources/catalog/catalog.opml that no longer serve a feed; it reads the document,
 * not the database. A scheduled check, never a PR gate: 111 publisher domains always have some outage or bot block.
 */
#[AsCommand(
    name: 'app:catalog:check-urls',
    description: 'Verify every catalog URL still serves a feed',
)]
final readonly class CheckCatalogUrlsCommand
{
    public function __construct(private CatalogUrlChecker $checker)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Check at most this many URLs')]
        ?int $limit = null,
    ): int {
        $report = $this->checker->check($limit === null ? null : max(1, $limit));

        if ($report->isHealthy()) {
            $io->success(\sprintf('All %d catalog URLs still serve a feed.', $report->checked));

            return Command::SUCCESS;
        }

        $io->error(\sprintf('%d of %d catalog URLs need attention:', \count($report->broken), $report->checked));
        $io->listing(array_map(
            static fn (BrokenCatalogUrlModel $broken): string
                => \sprintf('%s (%s): %s', $broken->title, $broken->url, $broken->reason),
            $report->broken,
        ));

        return Command::FAILURE;
    }
}
