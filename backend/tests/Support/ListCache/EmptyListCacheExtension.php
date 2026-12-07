<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Pages outlive a run while database ids restart, and a test can write past HTTP and list again: every test starts
 * with none of this worker's list-cache keys.
 */
final readonly class EmptyListCacheExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new EmptyListCacheBeforeEachTest());
    }
}
