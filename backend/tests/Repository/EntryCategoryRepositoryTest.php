<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Category;
use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\Feed;
use App\Repository\EntryCategoryRepository;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;
use App\Tests\DbTestCase;
use App\Tests\Support\QueryRecorder;

final class EntryCategoryRepositoryTest extends DbTestCase
{
    private EntryCategoryRepository $entryCategories;

    protected function setUp(): void
    {
        parent::setUp();
        /** @var EntryCategoryRepository $entryCategories */
        $entryCategories = $this->entityManager->getRepository(EntryCategory::class);
        $this->entryCategories = $entryCategories;
    }

    public function testNoIdsReadNothingWithoutAQuery(): void
    {
        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();

        self::assertSame([], $this->entryCategories->findDeclaredByEntryIds([]));
        self::assertSame([], $recorder->queries());
    }

    public function testDeclaredCategoriesComeInPositionOrderWithTheirScheme(): void
    {
        $feed = new Feed('https://declared.example/feed');
        $this->entityManager->persist($feed);
        $created = new \DateTimeImmutable('2026-09-07T00:00:00Z');
        $tagged = new Entry($feed, 'tagged', null, 'Tagged', $created, $created);
        $plain = new Entry($feed, 'plain', null, 'Plain', $created, $created);
        $schemed = new Category('tech', 'https://x.example/tax');
        $schemeless = new Category('sponsored', '');
        foreach ([$tagged, $plain, $schemed, $schemeless] as $row) {
            $this->entityManager->persist($row);
        }
        $this->entityManager->persist(new EntryCategory($tagged, $schemed, 1, 'Tech'));
        $this->entityManager->persist(new EntryCategory($tagged, $schemeless, 0, 'Sponsored'));
        $this->entityManager->flush();

        $declared = $this->entryCategories->findDeclaredByEntryIds([$tagged->requireId(), $plain->requireId()]);

        self::assertEquals([
            $tagged->requireId() => [
                new ParsedCategoryModel('Sponsored', null),
                new ParsedCategoryModel('Tech', 'https://x.example/tax'),
            ],
        ], $declared);
    }

    public function testEveryAskedEntryWithCategoriesIsKeyedByItsId(): void
    {
        $feed = new Feed('https://declared-many.example/feed');
        $this->entityManager->persist($feed);
        $created = new \DateTimeImmutable('2026-09-07T00:00:00Z');
        $first = new Entry($feed, 'first', null, 'First', $created, $created);
        $second = new Entry($feed, 'second', null, 'Second', $created, $created);
        $news = new Category('news', '');
        foreach ([$first, $second, $news] as $row) {
            $this->entityManager->persist($row);
        }
        $this->entityManager->persist(new EntryCategory($first, $news, 0, 'News'));
        $this->entityManager->persist(new EntryCategory($second, $news, 0, 'news'));
        $this->entityManager->flush();

        $declared = $this->entryCategories->findDeclaredByEntryIds([$first->requireId(), $second->requireId()]);

        self::assertEquals([
            $first->requireId() => [new ParsedCategoryModel('News', null)],
            $second->requireId() => [new ParsedCategoryModel('news', null)],
        ], $declared);
    }
}
