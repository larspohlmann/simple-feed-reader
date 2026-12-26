<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Doctrine\ContentWrite\ContentWriteObserverInterface;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;

final readonly class ListContentWrites implements ContentWriteObserverInterface
{
    /** A like or vote writes only counts and scores to `canonical_item`, and a cached page holds neither. */
    private const array SHARED_TABLES_BESIDES_CANONICAL_ITEM = [
        'entry',
        'entry_category',
        'feed',
        'lemmy_post',
        'link_card',
        'saved_entry_origin',
        'share_enrichment',
        'shared_link',
    ];

    /** Tables holding rows every reader's pages can show; a write to one changes other readers' pages. */
    public const array SHARED_TABLES = ['canonical_item', ...self::SHARED_TABLES_BESIDES_CANONICAL_ITEM];

    /** Tables owned by one reader; a declared request records what its write to one changes. */
    public const array READER_TABLES = [
        'discussion_vote',
        'entry_label',
        'entry_share',
        'entry_state',
        'label',
        'muted_entry',
        'network_exclusion',
        'social_account',
        'social_feed',
        'social_like',
        'subscription',
        'subscription_tag',
        'tag',
        'user_reading_settings',
    ];

    /** Every table a cached page reads; `ListContentWritesTest` fails when a page starts reading another. */
    public const array WATCHED_TABLES = [...self::SHARED_TABLES, ...self::READER_TABLES];

    public function __construct(
        private ListCacheMarks $marks,
        private DeclaredWrites $declaredWrites,
    ) {
    }

    public function recordWrites(array $tables): void
    {
        $effect = $this->declaredWrites->readDeclaredEffect();
        if ($effect->isRecordedForTheCaller() && array_intersect($tables, self::READER_TABLES) !== []) {
            $this->declaredWrites->recordReaderTableWrite();
        }
        if (array_intersect($tables, self::collectContentTables($effect)) !== []) {
            $this->marks->markContentChanged();
        }
    }

    /**
     * @return list<string>
     */
    private static function collectContentTables(ListCacheWriteEffect $effect): array
    {
        if (!$effect->isRecordedForTheCaller()) {
            return self::WATCHED_TABLES;
        }

        return $effect === ListCacheWriteEffect::RecordedByService
            ? self::SHARED_TABLES_BESIDES_CANONICAL_ITEM
            : self::SHARED_TABLES;
    }
}
