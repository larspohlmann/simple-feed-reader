<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\EntryCategory;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Repository\EntryCategoryRepository;
use App\Repository\MutedEntryRepository;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Ingestion\Ingest\ArrivedEntries;
use App\Service\Ingestion\Ingest\RewrittenEntries;
use App\Service\Library\Rule\Factory\EntryTextFactory;
use App\Service\Library\Rule\RuleMatcher;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;

/** ArrivedEntries, RewrittenEntries and their RuleMatcher over the real repositories, for the tests that assemble a write path. */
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

    public static function buildMatcher(EntityManagerInterface $entityManager, ClockInterface $clock): RuleMatcher
    {
        $rules = $entityManager->getRepository(Rule::class);
        $mutedEntries = $entityManager->getRepository(MutedEntry::class);
        Assert::assertInstanceOf(RuleRepository::class, $rules);
        Assert::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);
        $entryCategories = $entityManager->getRepository(EntryCategory::class);
        Assert::assertInstanceOf(EntryCategoryRepository::class, $entryCategories);

        return new RuleMatcher(
            new RuleCandidateRepository($entityManager),
            $rules,
            $mutedEntries,
            $entryCategories,
            new EntryTextFactory(AuthorHandlesWiring::build()),
            new NaiveUtcClock($clock),
        );
    }
}
