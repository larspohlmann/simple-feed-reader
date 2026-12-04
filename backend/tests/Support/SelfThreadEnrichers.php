<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Repository\EntryRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Service\Social\Bluesky\BlueskyReplyThreadSource;
use App\Service\Social\Bluesky\BlueskyThreadReplies;
use App\Service\Social\BlueskyPost\AppViewClient;
use App\Service\Social\BlueskyPost\PostEmbedRenderer;
use App\Service\Social\Social\Factory\ContinuationEntryFactory;
use App\Service\Social\Social\ReplyThreadSource\ReplyThreadSourceInterface;
use App\Service\Social\Social\SelfReplyChain;
use App\Service\Social\Social\SelfThreadEnricher;
use App\Service\Social\Social\SelfThreadFolder;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;

final class SelfThreadEnrichers
{
    private function __construct()
    {
    }

    public static function build(
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
        ReplyThreadSourceInterface $source,
        LoggerInterface $logger,
        SearchIndexWriterInterface $indexWriter = new RecordingSearchIndexWriter(),
    ): SelfThreadEnricher {
        return new SelfThreadEnricher(
            $entityManager,
            PostEnrichers::enrichments($entityManager),
            new ServiceLocator(['bluesky' => static fn () => $source, 'mastodon' => static fn () => $source]),
            new SelfReplyChain(),
            self::folder($entityManager, $clock),
            PostEnrichers::linkCards($entityManager),
            new NaiveUtcClock($clock),
            $logger,
            SocialRuleWiring::postAddresses(),
            EntryIndexers::with($indexWriter),
        );
    }

    /** An enricher over a source that answers nothing: for refresh tests with no self-thread rows. */
    public static function idle(EntityManagerInterface $entityManager, ClockInterface $clock): SelfThreadEnricher
    {
        return self::build($entityManager, $clock, new FakeReplyThreadSource(), new NullLogger());
    }

    /** An enricher reading Bluesky threads in public, through the given AppView. */
    public static function overBluesky(
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
        AppViewClient $appView,
    ): SelfThreadEnricher {
        $source = new BlueskyReplyThreadSource(
            SocialApiWiring::blueskySessions(new MockHttpClient()),
            $appView,
            new BlueskyThreadReplies(new PostEmbedRenderer(), SocialApiWiring::commentBodyRenderer()),
            6,
        );

        return self::build($entityManager, $clock, $source, new NullLogger());
    }

    public static function folder(EntityManagerInterface $entityManager, ClockInterface $clock): SelfThreadFolder
    {
        /** @var EntryRepository $entries */
        $entries = $entityManager->getRepository(Entry::class);

        return new SelfThreadFolder(
            $entityManager,
            new ContinuationEntryFactory(new NaiveUtcClock($clock), EntryUrlHashes::production()),
            PostEnrichers::entryLinks($entityManager),
            ThreadChains::parents($entityManager),
            $entries,
        );
    }
}
