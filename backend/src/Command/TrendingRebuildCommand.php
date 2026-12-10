<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Exception\TrendingBuildBusyException;
use App\Service\Curation\Trending\SnapshotBuilder\SnapshotBuilderInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:trending:rebuild',
    description: 'Build one window of one user now, due or not, and print how its stories matched the stored ones.',
)]
final readonly class TrendingRebuildCommand
{
    public function __construct(private SnapshotBuilderInterface $builder)
    {
    }

    public function __invoke(
        #[Argument('day or week')]
        TrendingWindow $window,
        SymfonyStyle $io,
        #[Option('The id of the user to build for')]
        ?int $user = null,
    ): int {
        if ($user === null) {
            $io->error('The --user option is required: the id of the user to build Trending for.');

            return Command::INVALID;
        }
        try {
            $report = $this->builder->build($user, $window)->toLogContext();
        } catch (TrendingBuildBusyException) {
            $io->warning('Skipped: another Trending build is running.');

            return Command::SUCCESS;
        }
        $io->table(
            ['figure', 'value'],
            array_map(null, array_keys($report), array_values($report)),
        );

        return Command::SUCCESS;
    }
}
