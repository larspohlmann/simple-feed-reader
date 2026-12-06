<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;

// Priority above DAMA's 100 so the pragmas run on the raw connection before any
// wrapping transaction starts — both of them are no-ops inside a transaction.
#[AsMiddleware(priority: 150)]
#[WithMonologChannel('doctrine')]
final readonly class SqliteConnectionSetupMiddleware implements Middleware
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        return new SqliteConnectionSetupDriver($driver, $this->logger);
    }
}
