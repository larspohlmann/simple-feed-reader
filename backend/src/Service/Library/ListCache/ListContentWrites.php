<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Doctrine\ContentWrite\ContentWriteObserverInterface;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;

final readonly class ListContentWrites implements ContentWriteObserverInterface
{
    /** Tables holding rows every reader's pages can show; a write to one changes other readers' pages. */
    public const array SHARED_TABLES = [
        'canonical_item',
        'entry',
        'entry_category',
        'feed',
        'lemmy_post',
        'link_card',
        'saved_entry_origin',
        'share_enrichment',
        'shared_link',
    ];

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
    ];

    /** Every table a cached page reads; `ListContentWritesTest` fails when a page starts reading another. */
    public const array WATCHED_TABLES = [...self::SHARED_TABLES, ...self::READER_TABLES];

    public function __construct(
        private ListCacheMarks $marks,
        private DeclaredWrites $declaredWrites,
        private ListCachePool $pool,
    ) {
    }

    public function recordWrites(array $tables): void
    {
        $effect = $this->declaredWrites->findDeclaredEffect();
        if (self::isRecordedForTheCaller($effect) && array_intersect($tables, self::READER_TABLES) !== []) {
            $this->recordReaderTableWrite();
        }
        if (array_intersect($tables, self::collectContentTables($effect)) !== []) {
            $this->marks->markContentChanged();
        }
    }

    /** A request killed before its response (a fatal, `max_execution_time`) never recorded the rows it committed. */
    public function settleUndecidedWrites(): void
    {
        if ($this->declaredWrites->hasUndecidedReaderTableWrite()) {
            $this->marks->markContentChanged();
        }
    }

    // Asking for the pool now reads the store setting, so the shutdown hook needs no database.
    private function recordReaderTableWrite(): void
    {
        if (!$this->declaredWrites->hasReaderTableWrite() && $this->pool->isAvailable()) {
            $contentWrites = \WeakReference::create($this);
            // Weak, so a test process does not keep every booted kernel alive until it exits.
            register_shutdown_function(static function () use ($contentWrites): void {
                $contentWrites->get()?->settleUndecidedWrites();
            });
        }
        $this->declaredWrites->recordReaderTableWrite();
    }

    private static function isRecordedForTheCaller(?ListCacheWriteEffect $effect): bool
    {
        return match ($effect) {
            ListCacheWriteEffect::ReadState,
            ListCacheWriteEffect::RecordedByService,
            ListCacheWriteEffect::ReaderWide => true,
            ListCacheWriteEffect::None, ListCacheWriteEffect::Refresh, null => false,
        };
    }

    /**
     * @return list<string>
     */
    private static function collectContentTables(?ListCacheWriteEffect $effect): array
    {
        if (!self::isRecordedForTheCaller($effect)) {
            return self::WATCHED_TABLES;
        }
        if ($effect !== ListCacheWriteEffect::RecordedByService) {
            return self::SHARED_TABLES;
        }

        // A like or vote writes only counts and scores here, and a cached page holds neither.
        return array_values(array_diff(self::SHARED_TABLES, ['canonical_item']));
    }
}
