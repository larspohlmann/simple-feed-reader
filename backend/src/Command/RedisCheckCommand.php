<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Operations\Redis\RedisProbe;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:redis:check',
    description: 'Report whether the configured Redis answers a PING',
)]
final class RedisCheckCommand extends Command
{
    public function __construct(private readonly RedisProbe $probe)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->probe->isConfigured()) {
            $io->writeln('Redis is not configured.');

            return Command::SUCCESS;
        }

        $failure = $this->probe->findFailure();
        if (null !== $failure) {
            $io->writeln($failure);

            return Command::FAILURE;
        }

        $io->writeln('Redis is reachable.');

        return Command::SUCCESS;
    }
}
