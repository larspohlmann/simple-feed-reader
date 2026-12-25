<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\RuleDigestRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\QueryRecorder;

/** What the read finds is LabelDigestSourceTest's to prove. */
final class RuleDigestRepositoryTest extends DbTestCase
{
    /** Unhinted, MySQL reads one page of the wide table for every labelled post. */
    public function testPointsMySqlToTheFoldKeysIndex(): void
    {
        self::assertStringContainsString(' idx_entry_fold_keys) */ ', $this->recordUnreadQuery());
    }

    /** With two label subqueries MySQL can join in, some plans list a post once for each of its labels. */
    public function testLeavesMySqlOneLabelSubqueryToJoinIn(): void
    {
        $joinable = '/(?:(?<!OR )EXISTS|IN) \(SELECT [^()]+ FROM entry_label(?:_rule)? /';

        self::assertSame(1, preg_match_all($joinable, $this->recordUnreadQuery()));
    }

    private function recordUnreadQuery(): string
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        self::getContainer()->get(RuleDigestRepository::class)
            ->findUnreadIdsForLabel(1, 1, new \DateTimeImmutable('2026-12-20 00:00:00'));

        $queries = $recorder->queriesMatching(' FROM entry_label_rule ');
        self::assertCount(1, $queries);

        return $queries[0];
    }
}
