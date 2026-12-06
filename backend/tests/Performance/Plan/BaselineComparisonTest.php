<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class BaselineComparisonTest extends TestCase
{
    private const KEY = 'UnreadCountRepository::perSubscription 0123456789';
    private const PREFIX = 'mark-read: UnreadCountRepository::perSubscription — ';
    private const UNSEEN_AGAINST_ONE_VARIANT = self::PREFIX
        . 'plan not seen before; differences to the closest of 1 recorded variant(s):';

    public function testTheSamePlanHasNoFindings(): void
    {
        $entry = $this->entry('ref', 'idx_a', 1200);

        self::assertSame([], $this->compare([self::KEY => $entry], [self::KEY => $entry]));
    }

    public function testAnyRecordedVariantPasses(): void
    {
        $recorded = $this->entry('ref', 'idx_a', 100)->withVariant($this->plan('ref', 'idx_b', 100));

        $otherVariant = $this->entry('ref', 'idx_b', 150);
        $firstVariant = $this->entry('ref', 'idx_a', 90);

        self::assertSame([], $this->compare([self::KEY => $recorded], [self::KEY => $otherVariant]));
        self::assertSame([], $this->compare([self::KEY => $recorded], [self::KEY => $firstVariant]));
    }

    public function testEveryVariantOfARunIsCompared(): void
    {
        $run = $this->entry('ref', 'idx_a', 100)->withVariant($this->plan('ref', 'idx_b', 100));

        self::assertSame(
            [self::UNSEEN_AGAINST_ONE_VARIANT, self::PREFIX . 'entry: key idx_a → idx_b'],
            $this->compare([self::KEY => $this->entry('ref', 'idx_a', 100)], [self::KEY => $run]),
        );
    }

    public function testAnUnseenPlanIsListedAgainstTheClosestVariant(): void
    {
        $recorded = $this->entry('ALL', null, 100)->withVariant($this->plan('ref', 'idx_a', 100));

        self::assertSame(
            [
                self::PREFIX . 'plan not seen before; differences to the closest of 2 recorded variant(s):',
                self::PREFIX . 'entry: key idx_a → idx_c',
            ],
            $this->compare([self::KEY => $recorded], [self::KEY => $this->entry('ref', 'idx_c', 100)]),
        );
    }

    public function testRowsAreJudgedAgainstTheMatchedVariantNotTheBusiest(): void
    {
        $recorded = $this->entry('ref', 'idx_a', 100)->withVariant($this->plan('ALL', null, 168000));

        self::assertSame(
            [self::PREFIX . 'entry: rows 100 → 250'],
            $this->compare([self::KEY => $recorded], [self::KEY => $this->entry('ref', 'idx_a', 250)]),
        );
    }

    public function testAChangedKeyNamesBothKeys(): void
    {
        $messages = $this->compare(
            [self::KEY => $this->entry('ref', 'idx_a', 100)],
            [self::KEY => $this->entry('ref', 'idx_b', 100)],
        );

        self::assertSame([self::UNSEEN_AGAINST_ONE_VARIANT, self::PREFIX . 'entry: key idx_a → idx_b'], $messages);
    }

    public function testAChangedAccessTypeIsReported(): void
    {
        $messages = $this->compare(
            [self::KEY => $this->entry('ref', null, 100)],
            [self::KEY => $this->entry('ALL', null, 100)],
        );

        self::assertSame([self::UNSEEN_AGAINST_ONE_VARIANT, self::PREFIX . 'entry: access ref → ALL'], $messages);
    }

    public function testChangedUsedKeyPartsAreReported(): void
    {
        $wider = $this->buildEntry(new StatementPlan(
            [new TablePlan('entry', 'ref', 'idx_a', ['feed_id', 'root_id'], 100)],
            false,
            false,
        ));

        self::assertSame(
            [self::UNSEEN_AGAINST_ONE_VARIANT, self::PREFIX . 'entry: key parts [feed_id] → [feed_id, root_id]'],
            $this->compare([self::KEY => $this->entry('ref', 'idx_a', 100)], [self::KEY => $wider]),
        );
    }

    public function testRowsMoreThanTwiceTheBaselineAreReported(): void
    {
        $messages = $this->compare(
            [self::KEY => $this->entry('ref', 'idx_a', 1200)],
            [self::KEY => $this->entry('ref', 'idx_a', 2520)],
        );

        self::assertSame([self::PREFIX . 'entry: rows 1.2k → 2.5k'], $messages);
    }

    public function testRowsUpToTwiceTheBaselineAreNot(): void
    {
        $messages = $this->compare(
            [self::KEY => $this->entry('ref', 'idx_a', 1000)],
            [self::KEY => $this->entry('ref', 'idx_a', 1900)],
        );

        self::assertSame([], $messages);
    }

    public function testLargeRowCountsAreAbbreviated(): void
    {
        $messages = $this->compare(
            [self::KEY => $this->entry('ref', 'idx_a', 1200)],
            [self::KEY => $this->entry('ref', 'idx_a', 168000)],
        );

        self::assertSame([self::PREFIX . 'entry: rows 1.2k → 168k'], $messages);
    }

    public function testAnExtraStatementIsNew(): void
    {
        $messages = $this->compare([], [self::KEY => $this->entry('ref', 'idx_a', 1)]);

        self::assertSame(['mark-read: new statement ' . self::KEY], $messages);
    }

    public function testAMissingStatementIsStale(): void
    {
        $messages = $this->compare([self::KEY => $this->entry('ref', 'idx_a', 1)], []);

        self::assertSame(['mark-read: stale baseline statement ' . self::KEY], $messages);
    }

    public function testAGainedFilesortIsReported(): void
    {
        $gained = $this->buildEntry(
            new StatementPlan([new TablePlan('entry', 'ref', 'idx_a', ['feed_id'], 5)], true, false),
        );

        self::assertSame(
            [self::UNSEEN_AGAINST_ONE_VARIANT, self::PREFIX . 'filesort no → yes'],
            $this->compare([self::KEY => $this->entry('ref', 'idx_a', 5)], [self::KEY => $gained]),
        );
    }

    public function testAChangedTableSetIsReported(): void
    {
        $joined = $this->buildEntry(new StatementPlan([
            new TablePlan('entry', 'ref', 'idx_a', ['feed_id'], 5),
            new TablePlan('feed', 'eq_ref', 'PRIMARY', [], 1),
        ], false, false));

        self::assertSame(
            [self::UNSEEN_AGAINST_ONE_VARIANT, self::PREFIX . 'tables [entry] → [entry, feed]'],
            $this->compare([self::KEY => $this->entry('ref', 'idx_a', 5)], [self::KEY => $joined]),
        );
    }

    public function testAReorderedJoinComparesEachTableWithItsOwnBaseline(): void
    {
        $subscriptionFirst = $this->buildEntry(new StatementPlan([
            new TablePlan('subscription', 'index', 'idx_user', [], 1132),
            new TablePlan('entry', 'ref', 'idx_entry_feed_root', [], 42),
            new TablePlan('entry_state', 'eq_ref', 'PRIMARY', [], 1),
        ], false, false));
        $entryFirst = $this->buildEntry(new StatementPlan([
            new TablePlan('entry', 'ref', 'idx_entry_parent', [], 70480),
            new TablePlan('entry_state', 'eq_ref', 'PRIMARY', [], 1),
            new TablePlan('subscription', 'index', 'idx_user', [], 1132),
        ], false, false));

        self::assertSame(
            [
                self::UNSEEN_AGAINST_ONE_VARIANT,
                self::PREFIX . 'tables [subscription, entry, entry_state] → [entry, entry_state, subscription]',
                self::PREFIX . 'entry: key idx_entry_feed_root → idx_entry_parent',
                self::PREFIX . 'entry: rows 42 → 70.5k',
            ],
            $this->compare([self::KEY => $subscriptionFirst], [self::KEY => $entryFirst]),
        );
    }

    public function testARepeatedTableIsPairedByOccurrence(): void
    {
        $twice = fn (string $secondKey): BaselineEntry => $this->buildEntry(new StatementPlan([
            new TablePlan('entry', 'ref', 'idx_a', [], 5),
            new TablePlan('entry', 'ref', $secondKey, [], 5),
        ], false, false));

        self::assertSame(
            [self::UNSEEN_AGAINST_ONE_VARIANT, self::PREFIX . 'entry: key idx_b → idx_c'],
            $this->compare([self::KEY => $twice('idx_b')], [self::KEY => $twice('idx_c')]),
        );
    }

    /**
     * @param array<string, BaselineEntry> $expected
     * @param array<string, BaselineEntry> $actual
     * @return list<string>
     */
    private function compare(array $expected, array $actual): array
    {
        return (new BaselineComparison())->compare('mark-read', $expected, $actual);
    }

    private function entry(string $accessType, ?string $key, int $rows): BaselineEntry
    {
        return $this->buildEntry($this->plan($accessType, $key, $rows));
    }

    private function buildEntry(StatementPlan $plan): BaselineEntry
    {
        return BaselineEntry::fromStatement('UnreadCountRepository::perSubscription', 'SELECT ?', $plan);
    }

    private function plan(string $accessType, ?string $key, int $rows): StatementPlan
    {
        return new StatementPlan([new TablePlan('entry', $accessType, $key, ['feed_id'], $rows)], false, false);
    }
}
