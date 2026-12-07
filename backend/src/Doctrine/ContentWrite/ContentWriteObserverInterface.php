<?php

declare(strict_types=1);

namespace App\Doctrine\ContentWrite;

interface ContentWriteObserverInterface
{
    /**
     * Called once a write is committed, with the raw names of the tables it changed.
     *
     * @param list<string> $tables
     */
    public function recordWrites(array $tables): void;
}
