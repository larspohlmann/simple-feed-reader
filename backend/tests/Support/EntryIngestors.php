<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Category;
use App\Entity\Entry;
use App\Entity\LemmyPost;
use App\Repository\CategoryRepository;
use App\Repository\EntryRepository;
use App\Service\Foundation\Html\DesktopViewport;
use App\Service\Foundation\Html\ImageVersions;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Ingestion\Category\CategoryNormalizer;
use App\Service\Ingestion\Ingest\BodySiteDiscussion;
use App\Service\Ingestion\Ingest\CanonicalItemWriter;
use App\Service\Ingestion\Ingest\CrossPostKeyRule\LemmyCrossPostKeyRule;
use App\Service\Ingestion\Ingest\CrossPostKeys;
use App\Service\Ingestion\Ingest\EntryCategoryWriter;
use App\Service\Ingestion\Ingest\EntryImageWriter;
use App\Service\Ingestion\Ingest\EntryIngestor;
use App\Service\Ingestion\Ingest\EntryTranscriptWriter;
use App\Service\Ingestion\Ingest\Factory\IngestedEntryFactory;
use App\Service\Ingestion\Ingest\FeedBodyImageVersions;
use App\Service\Ingestion\Ingest\FeedMetadataRecorder;
use App\Service\Ingestion\Ingest\IncomingEntryRules;
use App\Service\Ingestion\Ingest\LemmyPostWriter;
use App\Service\Ingestion\Ingest\PlatformEntryRules;
use App\Service\Ingestion\Ingest\StoredEntryRefresher;
use App\Service\Ingestion\Language\Factory\LanguageDetectionFactory;
use App\Service\Ingestion\Language\FeedLanguageResolver;
use App\Service\Ingestion\Language\LanguageGuess;
use App\Service\Social\Social\ProfileFeedTitle;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

/** An EntryIngestor over the EntityManager's real repositories: the one assembly the ingest and refresh tests share. */
final class EntryIngestors
{
    public static function build(EntityManagerInterface $entityManager, ClockInterface $clock): EntryIngestor
    {
        return self::withPlatformRules($entityManager, $clock, new PlatformEntryRules([]));
    }

    public static function withPlatformRules(
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
        PlatformEntryRules $platformRules,
    ): EntryIngestor {
        /** @var EntryRepository $entryRepository */
        $entryRepository = $entityManager->getRepository(Entry::class);
        /** @var CategoryRepository $categoryRepository */
        $categoryRepository = $entityManager->getRepository(Category::class);

        return new EntryIngestor(
            $entityManager,
            $entryRepository,
            EntryUrlHashes::production(),
            new EntryCategoryWriter($entityManager, $categoryRepository, new CategoryNormalizer()),
            new IncomingEntryRules($platformRules, new BodySiteDiscussion()),
            self::buildEntryFactory(),
            new FeedMetadataRecorder(
                new ProfileFeedTitle(SocialRuleWiring::profileFeeds()),
                new FeedLanguageResolver(new LanguageGuess(new LanguageDetectionFactory()->create())),
            ),
            new EntryTranscriptWriter($entityManager),
            self::buildLemmyPostWriter($entityManager),
            self::buildCanonicalItemWriter($entityManager, $clock),
        );
    }

    public static function refresher(
        EntityManagerInterface $entityManager,
        PlatformEntryRules $platformRules,
    ): StoredEntryRefresher {
        /** @var EntryRepository $entryRepository */
        $entryRepository = $entityManager->getRepository(Entry::class);

        return new StoredEntryRefresher(
            $entryRepository,
            new IncomingEntryRules($platformRules, new BodySiteDiscussion()),
            self::buildEntryFactory(),
            new EntryImageWriter(),
            self::buildLemmyPostWriter($entityManager),
            self::buildCanonicalItemWriter($entityManager, new NativeClock()),
        );
    }

    private static function buildEntryFactory(): IngestedEntryFactory
    {
        return new IngestedEntryFactory(
            new EntrySanitizer(new TrailingBlankRemover()),
            new FeedBodyImageVersions(new ImageVersions(new DesktopViewport())),
            new EntryImageWriter(),
            LanguageWiring::socialEntryLanguage(),
        );
    }

    private static function buildCanonicalItemWriter(
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
    ): CanonicalItemWriter {
        return new CanonicalItemWriter(
            CanonicalItems::buildLinker($entityManager, $clock),
            new CrossPostKeys([new LemmyCrossPostKeyRule(new UrlNormalizer())]),
        );
    }

    private static function buildLemmyPostWriter(EntityManagerInterface $entityManager): LemmyPostWriter
    {
        return new LemmyPostWriter($entityManager->getRepository(LemmyPost::class));
    }
}
