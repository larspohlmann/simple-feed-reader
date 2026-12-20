<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\PruneableInterface;

final class PruneableCachePool extends ArrayAdapter implements PruneableInterface
{
    public int $prunes = 0;

    public function __construct(private readonly bool $prunesCleanly = true)
    {
        parent::__construct();
    }

    public function prune(): bool
    {
        ++$this->prunes;

        return $this->prunesCleanly;
    }
}
