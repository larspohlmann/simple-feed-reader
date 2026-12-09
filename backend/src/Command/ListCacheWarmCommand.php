<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ListCacheStore;
use App\Service\Library\ListCache\ListCacheStores;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Operations\Redis\RedisProbe;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:list-cache:warm',
    description: 'Drop every cached list page and rebuild the views each reader opened',
)]
final class ListCacheWarmCommand extends Command
{
    public function __construct(
        private readonly RedisProbe $probe,
        private readonly ListPageRebuilder $rebuilder,
        private readonly ListCacheStores $stores,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!\in_array(ListCacheStore::Redis, $this->stores->offeredStores(), true)) {
            $io->writeln('Redis is not configured.');

            return Command::SUCCESS;
        }

        if (ListCacheStore::Redis !== $this->stores->activeStore()) {
            $io->writeln('List cache is turned off in the admin settings.');

            return Command::SUCCESS;
        }

        $failure = $this->probe->findFailure();
        if (null !== $failure) {
            $io->warning('The list cache was not warmed; lists are served from the database. ' . $failure);

            return Command::SUCCESS;
        }

        $userCount = $this->rebuilder->rebuildEveryone();
        $io->writeln(sprintf('Warmed the list cache for %d %s.', $userCount, 1 === $userCount ? 'user' : 'users'));

        return Command::SUCCESS;
    }
}
