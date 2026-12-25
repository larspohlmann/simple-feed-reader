<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Ingest;

use App\Entity\Category;
use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Repository\CategoryRepository;
use App\Service\Ingestion\Category\CategoryNormalizer;
use App\Service\Ingestion\Ingest\EntryCategoryWriter;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Tests\DbTestCase;
use App\Tests\Support\QueryRecorder;

final class EntryCategoryWriterTest extends DbTestCase
{
    private EntryCategoryWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();
        /** @var CategoryRepository $categoryRepository */
        $categoryRepository = $this->entityManager->getRepository(Category::class);
        $this->writer = new EntryCategoryWriter($this->entityManager, $categoryRepository, new CategoryNormalizer());
    }

    private function persistFeed(): Feed
    {
        $feed = new Feed('https://feed.test/' . uniqid('', true));
        $this->entityManager->persist($feed);

        return $feed;
    }

    private function persistEntry(Feed $feed, string $guid): Entry
    {
        $now = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $entry = new Entry($feed, $guid, 'https://x.test/' . $guid, 'T', $now, $now);
        $this->entityManager->persist($entry);

        return $entry;
    }

    private function parsed(string $guid, ParsedCategoryModel ...$categories): ParsedEntryModel
    {
        return new ParsedEntryModel(
            $guid,
            null,
            Headline::fromFeed('T'),
            null,
            null,
            null,
            null,
            categories: array_values($categories),
        );
    }

    public function testWritesLinksAndCreatesCategories(): void
    {
        $feed = $this->persistFeed();
        $entry = $this->persistEntry($feed, 'a');

        $parsed = $this->parsed('a', new ParsedCategoryModel('Politics'), new ParsedCategoryModel('World'));
        $this->writer->attachCategories([[$entry, $parsed->categories]]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $links = $this->entityManager->getRepository(EntryCategory::class)->findBy(['entry' => $entry->getId()]);
        self::assertCount(2, $links);
        $labels = array_map(static fn (EntryCategory $link): string => $link->getLabel(), $links);
        self::assertSame(['Politics', 'World'], $labels);
    }

    public function testTwoFeedsShareOneGlobalCategoryRow(): void
    {
        $feedA = $this->persistFeed();
        $feedB = $this->persistFeed();
        $entryA = $this->persistEntry($feedA, 'a');
        $entryB = $this->persistEntry($feedB, 'b');

        $this->writer->attachCategories([
            [$entryA, $this->parsed('a', new ParsedCategoryModel('Politics'))->categories],
        ]);
        $this->entityManager->flush();
        $this->writer->attachCategories([
            [$entryB, $this->parsed('b', new ParsedCategoryModel('POLITICS'))->categories],
        ]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertCount(
            1,
            $this->entityManager->getRepository(Category::class)->findBy(['canonicalKey' => 'politics']),
        );
    }

    public function testCreatesANewCategoryEvenWhenAnEarlierOneAlreadyExists(): void
    {
        $feed = $this->persistFeed();
        $seedEntry = $this->persistEntry($feed, 'seed');
        $this->writer->attachCategories([
            [$seedEntry, $this->parsed('seed', new ParsedCategoryModel('Politics'))->categories],
        ]);
        $this->entityManager->flush();

        $entry = $this->persistEntry($feed, 'a');
        $this->writer->attachCategories([
            [
                $entry,
                $this->parsed('a', new ParsedCategoryModel('Politics'), new ParsedCategoryModel('World'))->categories,
            ],
        ]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $links = $this->entityManager->getRepository(EntryCategory::class)->findBy(['entry' => $entry->getId()]);
        self::assertCount(2, $links);
    }

    public function testResolvingMultipleDistinctCategoriesCostsExactlyOneSelect(): void
    {
        $feed = $this->persistFeed();
        $entryA = $this->persistEntry($feed, 'a');
        $entryB = $this->persistEntry($feed, 'b');
        $this->entityManager->flush();

        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();

        $this->writer->attachCategories([
            [
                $entryA,
                $this->parsed('a', new ParsedCategoryModel('Politics'), new ParsedCategoryModel('World'))->categories,
            ],
            [$entryB, $this->parsed('b', new ParsedCategoryModel('Tech'))->categories],
        ]);

        self::assertCount(
            1,
            $recorder->queriesMatching('from category'),
            'attach() must resolve a batch of distinct categories in exactly one select, got:'
                . "\n" . implode("\n", $recorder->queries()),
        );
    }

    public function testAttachCategoriesWritesLinksForAnEntryReference(): void
    {
        $entry = $this->persistEntry($this->persistFeed(), 'ref');
        $this->entityManager->flush();
        $entryId = $entry->requireId();
        $this->entityManager->clear();

        $reference = $this->entityManager->getReference(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $reference);
        $this->writer->attachCategories([[
            $reference,
            [new ParsedCategoryModel('Sponsored'), new ParsedCategoryModel('Tech', 'https://x.example/tax')],
        ]]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $links = $this->entityManager->getRepository(EntryCategory::class)
            ->findBy(['entry' => $entryId], ['position' => 'ASC']);
        $labels = array_map(static fn (EntryCategory $link): string => $link->getLabel(), $links);
        self::assertSame(['Sponsored', 'Tech'], $labels);
        self::assertSame([0, 1], array_map(static fn (EntryCategory $link): int => $link->getPosition(), $links));
        self::assertSame('https://x.example/tax', $links[1]->getCategory()->getScheme());
    }

    public function testAttachCategoriesReusesAnExistingCategory(): void
    {
        $existing = new Category('sponsored', '');
        $this->entityManager->persist($existing);
        $entry = $this->persistEntry($this->persistFeed(), 'reuse');
        $this->entityManager->flush();

        $this->writer->attachCategories([[$entry, [new ParsedCategoryModel('Sponsored')]]]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertCount(1, $this->entityManager->getRepository(Category::class)->findAll());
        $links = $this->entityManager->getRepository(EntryCategory::class)->findBy(['entry' => $entry->getId()]);
        self::assertCount(1, $links);
        self::assertSame($existing->getId(), $links[0]->getCategory()->getId());
    }

    public function testALabelEndingInANoBreakSpaceReusesTheStoredCategory(): void
    {
        $existing = new Category('katholische kirche', '');
        $this->entityManager->persist($existing);
        $entry = $this->persistEntry($this->persistFeed(), 'nbsp');
        $this->entityManager->flush();

        $this->writer->attachCategories([[$entry, [new ParsedCategoryModel("Katholische Kirche\u{a0}")]]]);
        $this->entityManager->flush();

        self::assertSame([$existing], $this->entityManager->getRepository(Category::class)->findAll());
    }

    public function testAStoredKeyWithATrailingSpaceDoesNotBlockTheCleanOne(): void
    {
        $this->entityManager->persist(new Category('ruanda ', ''));
        $entry = $this->persistEntry($this->persistFeed(), 'padded');
        $this->entityManager->flush();

        $this->writer->attachCategories([[$entry, [new ParsedCategoryModel('Ruanda')]]]);
        $this->entityManager->flush();

        $links = $this->entityManager->getRepository(EntryCategory::class)->findBy(['entry' => $entry->getId()]);
        self::assertCount(1, $links);
        self::assertSame('ruanda', $links[0]->getCategory()->getCanonicalKey());
    }
}
