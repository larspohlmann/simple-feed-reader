<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\MutedEntry;
use App\Entity\MutedTerm;
use App\Enum\SocialNetwork;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Ingestion\Ingest\ArrivedEntries;
use App\Service\Ingestion\Ingest\RewrittenEntries;
use App\Service\Library\Mute\AuthorHandles;
use App\Service\Library\Mute\Factory\MutedEntryTextFactory;
use App\Service\Library\Mute\MutedEntryMatcher;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Service\Social\Bluesky\BlueskyAuthorHandleRule;
use App\Service\Social\Lemmy\LemmyAuthorHandleRule;
use App\Service\Social\Mastodon\MastodonAuthorHandleRule;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;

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

        return new MutedEntryMatcher(
            new MutedTermCandidateRepository($entityManager),
            $mutedTerms,
            $mutedEntries,
            new MutedEntryTextFactory(self::buildAuthorHandles()),
            new NaiveUtcClock($clock),
        );
    }

    private static function buildAuthorHandles(): AuthorHandles
    {
        return new AuthorHandles(new ServiceLocator([
            SocialNetwork::Bluesky->value => static fn (): BlueskyAuthorHandleRule => new BlueskyAuthorHandleRule(),
            SocialNetwork::Mastodon->value => static fn (): MastodonAuthorHandleRule => new MastodonAuthorHandleRule(),
            SocialNetwork::Lemmy->value => static fn (): LemmyAuthorHandleRule => new LemmyAuthorHandleRule(),
        ]));
    }
}
