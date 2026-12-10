<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\CatalogFeed;
use App\Service\Sourcing\Catalog\BundledCatalog;
use App\Tests\DbTestCase;
use App\Tests\Support\FindsConsoleCommands;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportCatalogCommandTest extends DbTestCase
{
    use FindsConsoleCommands;

    private function tester(): CommandTester
    {
        return new CommandTester($this->findCommand('app:catalog:import'));
    }

    public function testImportsTheShippedDocumentByDefault(): void
    {
        $tester = $this->tester();
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $catalog = self::getContainer()->get(BundledCatalog::class);
        self::assertInstanceOf(BundledCatalog::class, $catalog);

        $shippedFeedCount = $catalog->document()->feedCount();
        self::assertGreaterThan(0, $shippedFeedCount);
        self::assertCount($shippedFeedCount, $entityManager->getRepository(CatalogFeed::class)->findAll());
    }

    /**
     * The production start script runs the import on every start, so it passes
     * --if-empty. On a fresh install that is an ordinary import.
     */
    public function testIfEmptySeedsACatalogThatHasNothingInIt(): void
    {
        $tester = $this->tester();
        $tester->execute(['--if-empty' => true]);

        self::assertSame(0, $tester->getStatusCode());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertNotEmpty($entityManager->getRepository(CatalogFeed::class)->findAll());
    }

    /**
     * And on every start after that it must keep its hands off: the catalog in
     * the database is the admin's, including the rows they deleted from it.
     */
    public function testIfEmptyLeavesAnExistingCatalogUntouched(): void
    {
        $this->tester()->execute([]);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $feeds = $entityManager->getRepository(CatalogFeed::class);
        $deleted = $feeds->findAll()[0];
        $deletedUrl = $deleted->getUrl();
        $entityManager->remove($deleted);
        $entityManager->flush();
        $entityManager->clear();

        $tester = $this->tester();
        $tester->execute(['--if-empty' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('imported nothing', $tester->getDisplay());
        self::assertNull($feeds->findOneBy(['url' => $deletedUrl]));
    }

    public function testIfEmptyIsAValueLessFlagThatIsOffByDefault(): void
    {
        $option = $this->findCommand('app:catalog:import')->getDefinition()->getOption('if-empty');

        self::assertFalse($option->acceptValue());
        self::assertFalse($option->isNegatable());
        self::assertFalse($option->getDefault());
    }

    public function testWithoutIfEmptyANonEmptyCatalogIsImportedAgain(): void
    {
        $this->tester()->execute([]);

        $tester = $this->tester();
        $tester->execute([]);

        self::assertStringNotContainsString('imported nothing', $tester->getDisplay());
        self::assertStringContainsString('Catalog imported (merge)', $tester->getDisplay());
    }

    public function testAMissingFileIsAnError(): void
    {
        $tester = $this->tester();
        $tester->execute(['--file' => '/nonexistent/catalog.opml']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            'No readable catalog document at /nonexistent/catalog.opml.',
            $tester->getDisplay(),
        );
    }

    public function testAWhitespaceOnlyFileFallsBackToTheShippedDocument(): void
    {
        $tester = $this->tester();
        $tester->execute(['--file' => '   ']);

        self::assertSame(0, $tester->getStatusCode());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $catalog = self::getContainer()->get(BundledCatalog::class);
        self::assertInstanceOf(BundledCatalog::class, $catalog);

        self::assertCount(
            $catalog->document()->feedCount(),
            $entityManager->getRepository(CatalogFeed::class)->findAll(),
        );
    }

    public function testAnUnknownModeIsRefusedAndImportsNothing(): void
    {
        $tester = $this->tester();

        try {
            $tester->execute(['--mode' => 'nonsense']);
            self::fail('An unknown --mode must be refused.');
        } catch (InvalidOptionException) {
            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
            self::assertCount(0, $entityManager->getRepository(CatalogFeed::class)->findAll());
        }
    }

    public function testTheModeDefaultsToMerge(): void
    {
        $tester = $this->tester();
        $tester->execute([]);

        self::assertStringContainsString('Catalog imported (merge)', $tester->getDisplay());
    }

    public function testReplaceModeIsAccepted(): void
    {
        $tester = $this->tester();
        $tester->execute(['--mode' => 'replace']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Catalog imported (replace)', $tester->getDisplay());
    }
}
