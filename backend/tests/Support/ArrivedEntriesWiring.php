<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\EntryCategory;
use App\Entity\MutedEntry;
use App\Entity\MutedTerm;
use App\Repository\EntryCategoryRepository;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Ingestion\Ingest\ArrivedEntries;
use App\Service\Ingestion\Ingest\RewrittenEntries;
use App\Service\Library\Mute\Factory\MutedEntryTextFactory;
use App\Service\Library\Mute\MutedEntryMatcher;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;

/** ArrivedEntries, RewrittenEntries and their MutedEntryMatcher over the real repositories, for the tests that assemble a write path. */
final class ArrivedEntriesWiring
{
    private function __construct()
    {
    }

    public static function build(
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
        SearchIndexWriterInterface $indexWriter,
    ): ArrivedEntries {
        return new ArrivedEntries(
            EntryIndexers::with($indexWriter),
            CopyReadStatePropagators::build($entityManager, $clock),
            self::buildMatcher($entityManager, $clock),
        );
    }

    public static function buildRewritten(
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
        SearchIndexWriterInterface $indexWriter,
    ): RewrittenEntries {
        return new RewrittenEntries(EntryIndexers::with($indexWriter), self::buildMatcher($entityManager, $clock));
    }

    public static function buildMatcher(EntityManagerInterface $entityManager, ClockInterface $clock): MutedEntryMatcher
    {
        $mutedTerms = $entityManager->getRepository(MutedTerm::class);
        $mutedEntries = $entityManager->getRepository(MutedEntry::class);
        Assert::assertInstanceOf(MutedTermRepository::class, $mutedTerms);
        Assert::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);
        $entryCategories = $entityManager->getRepository(EntryCategory::class);
        Assert::assertInstanceOf(EntryCategoryRepository::class, $entryCategories);

        return new MutedEntryMatcher(
            new MutedTermCandidateRepository($entityManager),
            $mutedTerms,
            $mutedEntries,
            $entryCategories,
            new MutedEntryTextFactory(AuthorHandlesWiring::build()),
            new NaiveUtcClock($clock),
        );
    }
}
