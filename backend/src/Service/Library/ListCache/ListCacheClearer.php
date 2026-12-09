<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use Symfony\Component\HttpKernel\CacheClearer\CacheClearerInterface;

/** `cache:clear` drops every cached page, so a deploy that changes a list row's JSON serves no old shape. */
final readonly class ListCacheClearer implements CacheClearerInterface
{
    public function __construct(private ListPageStore $store)
    {
    }

    public function clear(string $cacheDir): void
    {
        $this->store->clearPages();
    }
}
