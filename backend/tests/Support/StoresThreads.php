<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\Feed;

trait StoresThreads
{
    use MutesEntries;

    /**
     * A root titled "Thread root" and a chain of continuations titled "Thread continuation N", each the previous one's
     * child.
     *
     * @return array{0: Entry, 1: list<Entry>}
     */
    private function persistThread(Feed $feed, int $continuations): array
    {
        $root = $this->persistEntry($feed, 'Thread root');
        $chain = [];
        $parent = $root;
        for ($position = 1; $position <= $continuations; ++$position) {
            $continuation = $this->persistEntry($feed, 'Thread continuation ' . $position);
            $continuation->setParent($parent);
            $chain[] = $continuation;
            $parent = $continuation;
        }
        $this->entityManager->flush();

        return [$root, $chain];
    }
}
