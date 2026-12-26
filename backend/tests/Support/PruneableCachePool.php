<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Clock\ClockInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\PruneableInterface;

final class PruneableCachePool extends ArrayAdapter implements PruneableInterface
{
    public int $prunes = 0;

    public function __construct(private readonly bool $prunesCleanly = true, ?ClockInterface $clock = null)
    {
        parent::__construct(clock: $clock);
    }

    public function prune(): bool
    {
        ++$this->prunes;

        return $this->prunesCleanly;
    }
}
