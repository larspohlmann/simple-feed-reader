<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Repository\EntryRepository;
use App\Repository\FeedRepository;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Ingestion\Ingest\PlatformEntryRules;
use App\Service\Ingestion\Refresh\FeedBodyParser;
use App\Service\Ingestion\Refresh\FeedOutcomePersister;
use App\Service\Ingestion\Refresh\FeedShareEnrichment;
use App\Service\Ingestion\Refresh\IncomingPageStore;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Service\Social\BlueskyPost\BlueskyEntryRule;
use App\Service\Social\BlueskyPost\PostEnricher;
use App\Service\Social\Social\DeletedPostTombstones;
use App\Service\Social\Social\SelfThreadEnricher;
use App\Service\Social\Social\ThreadParents;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;

/** A FeedOutcomePersister over the real repositories, the Bluesky rule included; each seam has a wither. */
final class FeedOutcomePersisters
{
    private EntityManagerInterface $flushingEntityManager;
    private SearchIndexWriterInterface $indexWriter;
    private LoggerInterface $logger;
    private ?SelfThreadEnricher $selfThreadEnricher = null;
    private DeletedPostTombstones $tombstones;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly FeedBodyParser $bodyParser,
    ) {
        $this->flushingEntityManager = $entityManager;
        $this->indexWriter = new RecordingSearchIndexWriter();
        $this->logger = new NullLogger();
        $this->tombstones = new DeletedPostTombstones(new ArrayAdapter(), $clock);
    }

    public static function fromContainer(
        ContainerInterface $container,
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
    ): self {
        $bodyParser = $container->get(FeedBodyParser::class);
        Assert::assertInstanceOf(FeedBodyParser::class, $bodyParser);

        return new self($entityManager, $clock, $bodyParser);
    }

    /** Only the outcome flushes go through this EntityManager; the repositories keep the real one. */
    public function flushingThrough(EntityManagerInterface $flushingEntityManager): self
    {
        $copy = clone $this;
        $copy->flushingEntityManager = $flushingEntityManager;

        return $copy;
    }

    public function indexingInto(SearchIndexWriterInterface $indexWriter): self
    {
        $copy = clone $this;
        $copy->indexWriter = $indexWriter;

        return $copy;
    }

    public function loggingTo(LoggerInterface $logger): self
    {
        $copy = clone $this;
        $copy->logger = $logger;

        return $copy;
    }

    public function foldingWith(SelfThreadEnricher $selfThreadEnricher): self
    {
        $copy = clone $this;
        $copy->selfThreadEnricher = $selfThreadEnricher;

        return $copy;
    }

    public function tombstones(): DeletedPostTombstones
    {
        return $this->tombstones;
    }

    public function idle(): FeedOutcomePersister
    {
        return $this->enrichingWith(PostEnrichers::idle($this->entityManager, $this->clock));
    }

    public function enrichingWith(PostEnricher $postEnricher): FeedOutcomePersister
    {
        /** @var FeedRepository $feeds */
        $feeds = $this->entityManager->getRepository(Feed::class);
        $scheduler = FeedSchedulers::build($this->clock);
        $shareEnrichment = new FeedShareEnrichment(
            $postEnricher,
            $this->selfThreadEnricher ?? SelfThreadEnrichers::idle($this->entityManager, $this->clock),
        );

        return new FeedOutcomePersister(
            $this->flushingEntityManager,
            $feeds,
            $this->bodyParser,
            $scheduler,
            new IncomingPageStore(
                $this->flushingEntityManager,
                EntryIngestors::withPlatformRules(
                    $this->entityManager,
                    $this->clock,
                    new PlatformEntryRules([new BlueskyEntryRule()]),
                ),
                EntryIngestors::refresher($this->entityManager, new PlatformEntryRules([new BlueskyEntryRule()])),
                $scheduler,
                $shareEnrichment,
                PostEnrichers::queue($this->entityManager, $this->clock),
                $this->threadParents(),
                $this->tombstones,
                ArrivedEntriesWiring::build($this->entityManager, $this->clock, $this->indexWriter),
            ),
            $shareEnrichment,
            $this->logger,
        );
    }

    private function threadParents(): ThreadParents
    {
        $entries = $this->entityManager->getRepository(Entry::class);
        Assert::assertInstanceOf(EntryRepository::class, $entries);

        return new ThreadParents(
            ThreadChains::repository($this->entityManager),
            new UrlNormalizer(),
            EntryIndexers::with($this->indexWriter),
            $entries,
        );
    }
}
