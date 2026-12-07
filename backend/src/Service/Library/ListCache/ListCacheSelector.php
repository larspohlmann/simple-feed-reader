<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Library\ListCache\EntryListPages\CachedEntryListPages;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;

final readonly class ListCacheSelector
{
    public function __construct(private RedisConnectionFactory $connectionFactory)
    {
    }

    public function selectEntryListPages(
        EntryListPagesInterface $plain,
        CachedEntryListPages $cached,
    ): EntryListPagesInterface {
        return $this->connectionFactory->isConfigured() ? $cached : $plain;
    }
}
