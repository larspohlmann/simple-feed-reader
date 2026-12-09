<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Event\ListCacheSwitched;
use App\Service\Library\ListCache\ListCachePool;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: ListCacheSwitched::class, method: '__invoke')]
final readonly class ListCacheSwitchedListener
{
    public function __construct(private ListCachePool $pool)
    {
    }

    public function __invoke(ListCacheSwitched $event): void
    {
        $this->pool->clearStore($event->previous);
    }
}
