<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Entity\Category;
use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Repository\CategoryRepository;
use App\Service\Ingestion\Category\CategoryNormalizer;
use App\Service\Ingestion\Category\Model\NormalizedCategoryModel;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Resolves feed-declared categories of newly created entries to shared
 * Category rows, then writes the per-entry links. Write-once: only for
 * entries just created (ingest, backup restore), never on refresh. The caller flushes.
 */
final readonly class EntryCategoryWriter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CategoryRepository $categories,
        private CategoryNormalizer $normalizer,
    ) {
    }

    /**
     * @param list<array{0: Entry, 1: ParsedEntryModel}> $pairs
     */
    public function attach(array $pairs): void
    {
        $this->attachCategories(array_map(
            static fn (array $pair): array => [$pair[0], $pair[1]->categories],
            $pairs,
        ));
    }

    /**
     * @param list<array{0: Entry, 1: list<ParsedCategoryModel>}> $entriesWithCategories
     */
    public function attachCategories(array $entriesWithCategories): void
    {
        $entriesWithCategories = $this->normalizeEach($entriesWithCategories);
        $resolvedByIdentity = $this->resolveCategories($this->distinctCategories($entriesWithCategories));
        $this->writeLinks($entriesWithCategories, $resolvedByIdentity);
    }

    /**
     * @param list<array{0: Entry, 1: list<ParsedCategoryModel>}> $entriesWithCategories
     *
     * @return list<array{0: Entry, 1: list<NormalizedCategoryModel>}>
     */
    private function normalizeEach(array $entriesWithCategories): array
    {
        return array_map(
            fn (array $pair): array => [$pair[0], $this->normalizer->normalize($pair[1])],
            $entriesWithCategories,
        );
    }

    /**
     * @param list<array{0: Entry, 1: list<NormalizedCategoryModel>}> $entriesWithCategories
     *
     * @return array<string, NormalizedCategoryModel>
     */
    private function distinctCategories(array $entriesWithCategories): array
    {
        $distinct = [];
        foreach ($entriesWithCategories as [, $categories]) {
            foreach ($categories as $category) {
                $distinct[$category->identity()] = $category;
            }
        }

        return $distinct;
    }

    /**
     * @param array<string, NormalizedCategoryModel> $distinct
     *
     * @return array<string, Category>
     */
    private function resolveCategories(array $distinct): array
    {
        $resolved = $this->categories->findExistingByIdentities(array_values($distinct));

        foreach ($distinct as $identity => $category) {
            if (isset($resolved[$identity])) {
                continue;
            }
            $created = new Category($category->canonicalKey, $category->scheme);
            $this->entityManager->persist($created);
            $resolved[$identity] = $created;
        }

        return $resolved;
    }

    /**
     * @param list<array{0: Entry, 1: list<NormalizedCategoryModel>}> $entriesWithCategories
     * @param array<string, Category>                            $resolvedByIdentity
     */
    private function writeLinks(array $entriesWithCategories, array $resolvedByIdentity): void
    {
        foreach ($entriesWithCategories as [$entry, $categories]) {
            foreach ($categories as $position => $category) {
                $this->entityManager->persist(new EntryCategory(
                    $entry,
                    $resolvedByIdentity[$category->identity()],
                    $position,
                    $category->displayLabel,
                ));
            }
        }
    }
}
