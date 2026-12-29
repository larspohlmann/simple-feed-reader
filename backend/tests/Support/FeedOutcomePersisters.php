<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Feed;
use App\Repository\FeedRepository;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Ingestion\Ingest\PlatformEntryRules;
use App\Service\Ingestion\Refresh\FeedBodyParser;
use App\Service\Ingestion\Refresh\FeedOutcomePersister;
use App\Service\Ingestion\Refresh\FeedShareEnrichment;
use App\Service\Ingestion\Refresh\IncomingPageStore;
use App\Service\Ingestion\Refresh\UnstorableFeedPostponer;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Social\BlueskyPost\BlueskyEntryRule;
use App\Service\Social\BlueskyPost\PostEnricher;
use App\Service\Social\Social\DeletedPostTombstones;
use App\Service\Social\Social\SelfThreadEnricher;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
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
    private HostThrottle $hostThrottle;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly FeedBodyParser $bodyParser,
        private readonly ManagerReopener $managerReopener,
    ) {
        $this->flushingEntityManager = $entityManager;
        $this->indexWriter = new RecordingSearchIndexWriter();
        $this->logger = new NullLogger();
        $this->tombstones = new DeletedPostTombstones(new ArrayAdapter(), $clock);
        $this->hostThrottle = HostThrottles::build($clock);
    }

    public static function fromContainer(
        ContainerInterface $container,
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
    ): self {
        $bodyParser = $container->get(FeedBodyParser::class);
        Assert::assertInstanceOf(FeedBodyParser::class, $bodyParser);

        return new self($entityManager, $clock, $bodyParser, self::managerReopener($container));
    }

    public static function managerReopener(ContainerInterface $container): ManagerReopener
    {
        $registry = $container->get('doctrine');
        Assert::assertInstanceOf(ManagerRegistry::class, $registry);

        return new ManagerReopener($registry);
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

    #[\NoDiscard]
    public function throttlingHostsWith(HostThrottle $hostThrottle): self
    {
        $copy = clone $this;
        $copy->hostThrottle = $hostThrottle;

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
        $scheduler = FeedSchedulers::build($this->clock, $this->hostThrottle);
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
                ThreadChains::parents($this->entityManager),
                $this->tombstones,
                ArrivedEntriesWiring::build($this->entityManager, $this->clock, $this->indexWriter),
                EntryIndexers::with($this->indexWriter),
            ),
            $shareEnrichment,
            new UnstorableFeedPostponer($this->managerReopener, $this->entityManager, $feeds, $scheduler),
            $this->logger,
        );
    }
}
