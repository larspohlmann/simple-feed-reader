<?php

declare(strict_types=1);

namespace App\Doctrine\ContentWrite;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

// The default priority places it outside dama's StaticDriver (100): it sees the app's transactions, not the test's.
#[AsMiddleware]
final readonly class ContentWriteMiddleware implements Middleware
{
    public function __construct(private ContentWriteObserverInterface $observer)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        return new ContentWriteDriver($driver, $this->observer);
    }
}
