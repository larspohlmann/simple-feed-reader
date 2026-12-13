<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\TrendingEntryAnalysis;
use App\Entity\TrendingSnapshot;
use App\Entity\TrendingStory;
use App\Entity\TrendingStoryFollow;
use App\Entity\TrendingStoryPlacement;
use App\Entity\User;
use App\Repository\TrendingEntryRepository;
use App\Repository\TrendingSnapshotRepository;
use App\Repository\TrendingStoryFollowRepository;
use App\Repository\TrendingStoryHistoryRepository;
use App\Repository\TrendingStoryPlacementRepository;
use App\Service\Curation\Trending\CardLanguage;
use App\Service\Curation\Trending\FallbackChoice;
use App\Service\Curation\Trending\FallbackTitles;
use App\Service\Curation\Trending\HeadlineFiller;
use App\Service\Curation\Trending\HeadlineMarkers;
use App\Service\Curation\Trending\ReaderWindows;
use App\Service\Curation\Trending\SnapshotBuilder\TrendingSnapshotBuilder;
use App\Service\Curation\Trending\StoryBuildPolicy\DayStoryBuildPolicy;
use App\Service\Curation\Trending\StoryBuildPolicy\WeekStoryBuildPolicy;
use App\Service\Curation\Trending\StoryGrouping;
use App\Service\Curation\Trending\StoryLinks;
use App\Service\Curation\Trending\StoryLinkSource\HeadlineLinks;
use App\Service\Curation\Trending\StoryLinkSource\SharedUrlLinks;
use App\Service\Curation\Trending\StoryMatching;
use App\Service\Curation\Trending\StorySagas;
use App\Service\Curation\Trending\StoryTickGrouping;
use App\Service\Curation\Trending\TrendingBuildLock;
use App\Service\Curation\Trending\TrendingDayTick;
use App\Service\Curation\Trending\TrendingGrouping;
use App\Service\Curation\Trending\TrendingRebuild;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Ingestion\Language\Factory\LanguageDetectionFactory;
use App\Service\Ingestion\Language\LanguageGuess;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Trending services built by hand: the test container hands out none of the ones used once. */
final class TrendingWiring
{
    public static function rebuild(
        EntityManagerInterface $entityManager,
        ManagerRegistry $registry,
        ClockInterface $clock,
        LockFactory $lockFactory = new LockFactory(new InMemoryStore()),
        LoggerInterface $logger = new NullLogger(),
    ): TrendingRebuild {
        return new TrendingRebuild(
            self::snapshotBuilder($entityManager, $clock, $lockFactory),
            self::dayTick($entityManager, $clock, $lockFactory),
            self::snapshots($entityManager),
            new TrendingEntryRepository($entityManager),
            $entityManager->getRepository(User::class),
            new NaiveUtcClock($clock),
            $logger,
            new ManagerReopener($registry),
        );
    }

    public static function snapshotBuilder(
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
        LockFactory $lockFactory = new LockFactory(new InMemoryStore()),
    ): TrendingSnapshotBuilder {
        return new TrendingSnapshotBuilder(
            self::grouping($entityManager),
            new TrendingEntryRepository($entityManager),
            self::policies($entityManager),
            self::history($entityManager),
            self::placements($entityManager),
            self::snapshots($entityManager),
            $entityManager,
            new NaiveUtcClock($clock),
            new TrendingBuildLock($lockFactory),
        );
    }

    public static function dayTick(
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
        LockFactory $lockFactory = new LockFactory(new InMemoryStore()),
    ): TrendingDayTick {
        return new TrendingDayTick(
            self::grouping($entityManager),
            new StoryTickGrouping(self::storyLinks()),
            self::fallbackTitles($entityManager),
            self::history($entityManager),
            self::placements($entityManager),
            self::snapshots($entityManager),
            $entityManager,
            new NaiveUtcClock($clock),
            new TrendingBuildLock($lockFactory),
        );
    }

    public static function history(EntityManagerInterface $entityManager): TrendingStoryHistoryRepository
    {
        return new TrendingStoryHistoryRepository($entityManager);
    }

    public static function placements(EntityManagerInterface $entityManager): TrendingStoryPlacementRepository
    {
        return $entityManager->getRepository(TrendingStoryPlacement::class);
    }

    public static function policies(EntityManagerInterface $entityManager): ContainerInterface
    {
        $matching = new StoryMatching();
        $fallbackTitles = self::fallbackTitles($entityManager);

        return new ServiceLocator([
            'day' => static fn (): DayStoryBuildPolicy => new DayStoryBuildPolicy($matching, $fallbackTitles),
            'week' => static fn (): WeekStoryBuildPolicy => new WeekStoryBuildPolicy(
                $matching,
                self::history($entityManager),
                $fallbackTitles,
                new StorySagas(),
            ),
        ]);
    }

    public static function fallbackTitles(EntityManagerInterface $entityManager): FallbackTitles
    {
        return new FallbackTitles(
            new TrendingEntryRepository($entityManager),
            new HeadlineMarkers(),
            new FallbackChoice(),
        );
    }

    public static function grouping(
        EntityManagerInterface $entityManager,
        LoggerInterface $logger = new NullLogger(),
    ): TrendingGrouping {
        return new TrendingGrouping(
            new TrendingEntryRepository($entityManager),
            self::filler(),
            StemmingWiring::equivalents(),
            self::storyLinks(),
            new StoryGrouping(),
            self::cardLanguage(),
            $entityManager->getRepository(User::class),
            $entityManager->getRepository(TrendingEntryAnalysis::class),
            $logger,
        );
    }

    public static function cardLanguage(): CardLanguage
    {
        return new CardLanguage(new LanguageGuess((new LanguageDetectionFactory())->createForFeedLanguages()));
    }

    public static function filler(): HeadlineFiller
    {
        return new HeadlineFiller(StemmingWiring::stopWordStems());
    }

    public static function storyLinks(): StoryLinks
    {
        return new StoryLinks(new ServiceLocator([
            TaggedItemOf::index(HeadlineLinks::class) => static fn (): HeadlineLinks => new HeadlineLinks(),
            TaggedItemOf::index(SharedUrlLinks::class) => static fn (): SharedUrlLinks => new SharedUrlLinks(),
        ]));
    }

    public static function snapshots(EntityManagerInterface $entityManager): TrendingSnapshotRepository
    {
        return $entityManager->getRepository(TrendingSnapshot::class);
    }

    public static function readerWindows(EntityManagerInterface $entityManager, ClockInterface $clock): ReaderWindows
    {
        return new ReaderWindows(
            self::snapshots($entityManager),
            $entityManager->getRepository(TrendingStory::class),
            new NaiveUtcClock($clock),
        );
    }

    public static function follows(EntityManagerInterface $entityManager): TrendingStoryFollowRepository
    {
        return $entityManager->getRepository(TrendingStoryFollow::class);
    }

    private function __construct()
    {
    }
}
