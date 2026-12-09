<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\PruneableInterface;

final class CountingPruneableAdapter extends ArrayAdapter implements PruneableInterface
{
    public int $prunes = 0;

    public function prune(): bool
    {
        ++$this->prunes;

        return true;
    }
}
