<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\EntryCategory;
use App\Entity\EntryLabel;
use App\Entity\Label;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Repository\EntryCategoryRepository;
use App\Repository\EntryCopyRepository;
use App\Repository\EntryLabelRepository;
use App\Repository\LabelRepository;
use App\Repository\MutedEntryRepository;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Ingestion\Ingest\ArrivedEntries;
use App\Service\Ingestion\Ingest\RewrittenEntries;
use App\Service\Library\Label\RuleActionHandler\LabelActionHandler;
use App\Service\Library\Mute\RuleActionHandler\MuteActionHandler;
use App\Service\Library\Rule\Factory\EntryTextFactory;
use App\Service\Library\Rule\RuleActions;
use App\Service\Library\Rule\RuleMatcher;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;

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
        return self::buildMatcherWithActions($entityManager, self::buildRuleActions($entityManager, $clock));
    }

    public static function buildMatcherWithActions(
        EntityManagerInterface $entityManager,
        RuleActions $actions,
    ): RuleMatcher {
        $rules = $entityManager->getRepository(Rule::class);
        Assert::assertInstanceOf(RuleRepository::class, $rules);
        $entryCategories = $entityManager->getRepository(EntryCategory::class);
        Assert::assertInstanceOf(EntryCategoryRepository::class, $entryCategories);

        return new RuleMatcher(
            new RuleCandidateRepository($entityManager),
            $rules,
            $entryCategories,
            new EntryTextFactory(AuthorHandlesWiring::build()),
            $actions,
        );
    }

    public static function buildRuleActions(EntityManagerInterface $entityManager, ClockInterface $clock): RuleActions
    {
        $mutedEntries = $entityManager->getRepository(MutedEntry::class);
        Assert::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);
        $entryLabels = $entityManager->getRepository(EntryLabel::class);
        Assert::assertInstanceOf(EntryLabelRepository::class, $entryLabels);
        $labels = $entityManager->getRepository(Label::class);
        Assert::assertInstanceOf(LabelRepository::class, $labels);

        return new RuleActions(new ServiceLocator([
            TaggedItemOf::index(MuteActionHandler::class) => static fn (): MuteActionHandler => new MuteActionHandler(
                $mutedEntries,
                new NaiveUtcClock($clock),
            ),
            TaggedItemOf::index(LabelActionHandler::class) => static fn (): LabelActionHandler
                => new LabelActionHandler($entryLabels, new EntryCopyRepository($entityManager), $labels),
        ]));
    }
}
