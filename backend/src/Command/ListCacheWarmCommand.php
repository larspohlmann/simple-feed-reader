<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ListCacheStore;
use App\Service\Library\ListCache\ListCachePool;
use App\Service\Library\ListCache\ListCacheStores;
use App\Service\Library\ListCache\ListPageRebuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:list-cache:warm',
    description: 'Rebuild the views each reader opened',
)]
final class ListCacheWarmCommand
{
    public function __construct(
        private readonly ListCacheStores $stores,
        private readonly ListCachePool $pool,
        private readonly ListPageRebuilder $rebuilder,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (ListCacheStore::Off === $this->stores->activeStore()) {
            $io->writeln(ListCacheStore::Redis === $this->stores->storedStore()
                ? 'Redis is not configured, so the list cache is off.'
                : 'The list cache is off in the admin settings.');

            return Command::SUCCESS;
        }

        if (!$this->pool->isAvailable()) {
            $io->warning('The list cache was not warmed; lists are served from the database.');

            return Command::SUCCESS;
        }

        $userCount = $this->rebuilder->rebuildEveryone();
        $io->writeln(sprintf('Warmed the list cache for %d %s.', $userCount, 1 === $userCount ? 'user' : 'users'));

        return Command::SUCCESS;
    }
}
