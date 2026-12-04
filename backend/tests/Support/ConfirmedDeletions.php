<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Repository\PostRemovalRepository;
use App\Repository\RowIds;
use App\Repository\ThreadChainRepository;
use App\Service\Social\Social\ConfirmedDeletion;
use App\Service\Social\Social\DeletedPostTombstones;
use App\Service\Social\Social\HomeServerCheck\HomeServerCheckInterface;
use App\Service\Social\Social\LocalPostRemoval;
use App\Service\Social\Social\SocialCountsCache;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class ConfirmedDeletions
{
    public static function askingOf(
        EntityManagerInterface $entityManager,
        HomeServerCheckInterface $homeServer,
    ): ConfirmedDeletion {
        $askHomeServer = static fn (): HomeServerCheckInterface => $homeServer;
        $threadChains = new ThreadChainRepository($entityManager, new RowIds($entityManager));

        return new ConfirmedDeletion(
            new LocalPostRemoval(
                new PostRemovalRepository($entityManager, $threadChains),
                $threadChains,
                new DeletedPostTombstones(new ArrayAdapter(), new MockClock('2026-11-02 12:00:00')),
                EntryIndexers::with(new RecordingSearchIndexWriter()),
                new SocialCountsCache(new ArrayAdapter(), SocialRuleWiring::postAddresses()),
            ),
            new ServiceLocator(['mastodon' => $askHomeServer, 'bluesky' => $askHomeServer]),
            SocialRuleWiring::postAddresses(),
            SocialRuleWiring::privateFeedRules(),
        );
    }
}
