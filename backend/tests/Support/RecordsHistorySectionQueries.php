<?php

declare(strict_types=1);

namespace App\Tests\Support;

/** Tells the favorites history query apart from the shared, liked, kept and viewed ones in the recorded SQL. */
trait RecordsHistorySectionQueries
{
    use RecordsQueries;

    private const string FAVORITES_SQL = '/favorited_at IS NOT NULL ORDER BY \w+\.favorited_at DESC/';
    private const string HISTORY_SECTION_SQL
        = '/(shared_at|liked_at|voted_at|viewed_at) DESC|kept_at IS NOT NULL AND \w+\.favorited_at IS NULL/';

    /** @return list<string> */
    private function recordedHistorySectionQueries(): array
    {
        return $this->recordedQueriesMatching(self::HISTORY_SECTION_SQL);
    }

    private function assertReadFavoritesAloneFromTheHistory(): void
    {
        self::assertCount(1, $this->recordedQueriesMatching(self::FAVORITES_SQL));
        self::assertSame([], $this->recordedHistorySectionQueries());
    }
}
