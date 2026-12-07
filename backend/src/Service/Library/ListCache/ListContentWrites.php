<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Doctrine\ContentWrite\ContentWriteObserverInterface;

final readonly class ListContentWrites implements ContentWriteObserverInterface
{
    /** Every table a cached page reads; `ListContentWritesTest` fails when a page starts reading another. */
    public const array WATCHED_TABLES = [
        'canonical_item',
        'discussion_vote',
        'entry',
        'entry_category',
        'entry_label',
        'entry_share',
        'entry_state',
        'feed',
        'label',
        'lemmy_post',
        'link_card',
        'muted_entry',
        'network_exclusion',
        'saved_entry_origin',
        'share_enrichment',
        'shared_link',
        'social_account',
        'social_feed',
        'social_like',
        'subscription',
        'subscription_tag',
        'tag',
    ];

    public function __construct(private ListCacheMarks $marks)
    {
    }

    public function recordWrites(array $tables): void
    {
        if (array_intersect($tables, self::WATCHED_TABLES) !== []) {
            $this->marks->markContentChanged();
        }
    }
}
