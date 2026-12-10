<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\CatalogCategoryRepository;
use App\Service\Sourcing\Catalog\BundledCatalog;
use App\Service\Sourcing\Catalog\CatalogDocument;
use App\Service\Sourcing\Catalog\CatalogImporter;
use App\Service\Sourcing\Catalog\Exception\InvalidCatalogDocumentException;
use App\Service\Sourcing\Catalog\Model\CatalogImportMode;
use App\Service\Sourcing\Catalog\Model\ParsedCatalogModel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Imports a catalog document from disk (default: the one this release ships) to seed an install without the UI. */
#[AsCommand(
    name: 'app:catalog:import',
    description: 'Import a catalog OPML document',
)]
final readonly class ImportCatalogCommand
{
    public function __construct(
        private CatalogImporter $importer,
        private CatalogDocument $parser,
        private BundledCatalog $bundled,
        private CatalogCategoryRepository $categories,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Path to a catalog OPML document')]
        ?string $file = null,
        #[Option('merge or replace')]
        CatalogImportMode $mode = CatalogImportMode::Merge,
        #[Option('Import only while the catalog is still empty')]
        bool $ifEmpty = false,
    ): int {
        // The seeding guard the production start script relies on: it runs on
        // every start, and a catalog the admin has since edited is theirs.
        if ($ifEmpty && !$this->categories->isEmpty()) {
            $io->info('The catalog already holds categories — imported nothing.');

            return Command::SUCCESS;
        }

        try {
            $document = $this->document($file);
        } catch (InvalidCatalogDocumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $result = $this->importer->import($document, $mode);

        $io->success(\sprintf(
            'Catalog imported (%s): categories +%d ~%d -%d, feeds +%d ~%d -%d.',
            $mode->value,
            $result->categoriesCreated,
            $result->categoriesUpdated,
            $result->categoriesRemoved,
            $result->feedsCreated,
            $result->feedsUpdated,
            $result->feedsRemoved,
        ));

        return Command::SUCCESS;
    }

    /** The document named by --file, or the one this release ships. */
    private function document(?string $file): ParsedCatalogModel
    {
        $path = ConsoleOption::parseText($file);

        return $path === null ? $this->bundled->document() : $this->read($path);
    }

    private function read(string $path): ParsedCatalogModel
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidCatalogDocumentException(
                \sprintf('No readable catalog document at %s.', $path),
            );
        }

        return $this->parser->parse((string) file_get_contents($path));
    }
}
