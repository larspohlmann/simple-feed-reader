<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class PlanPinTest extends TestCase
{
    private const string ORIGIN = 'UnreadCountRepository::perSubscription';

    public function testItHoldsWhenEveryReadOfTheTableUsesTheKey(): void
    {
        $plans = [self::ORIGIN => [
            $this->buildPlan(new TablePlan('subscription', 'ref', 'idx_subscription_user', ['user_id'], 40)),
            $this->buildPlan($this->readEntry('idx_entry_feed_root')),
            $this->buildPlan($this->readEntry('idx_entry_feed_root')),
        ]];

        self::assertSame([], $this->pin()->collectViolations($plans));
    }

    public function testOnlyTheFirstReadOfTheTableInAStatementIsJudged(): void
    {
        $plans = [self::ORIGIN => [
            new StatementPlan(
                [$this->readEntry('idx_entry_feed_root'), $this->readEntry('idx_entry_url_hash')],
                false,
                false,
            ),
        ]];

        self::assertSame([], $this->pin()->collectViolations($plans));
    }

    public function testAnotherKeyFailsOncePerKey(): void
    {
        $plans = [self::ORIGIN => [
            $this->buildPlan($this->readEntry('idx_entry_parent')),
            $this->buildPlan($this->readEntry('idx_entry_feed_root')),
            $this->buildPlan($this->readEntry('idx_entry_parent')),
            $this->buildPlan($this->readEntry(null)),
        ]];

        self::assertSame(
            [
                self::ORIGIN . ' — entry: expected key idx_entry_feed_root, got idx_entry_parent',
                self::ORIGIN . ' — entry: expected key idx_entry_feed_root, got none',
            ],
            $this->pin()->collectViolations($plans),
        );
    }

    public function testAnOriginThatEmittedNoStatementFails(): void
    {
        $plans = ['SubscriptionEntryCountRepository::forUser' => [$this->buildPlan($this->readEntry('PRIMARY'))]];

        self::assertSame(
            [self::ORIGIN . ' — entry: expected key idx_entry_feed_root, but the origin emitted no statement'],
            $this->pin()->collectViolations($plans),
        );
    }

    public function testAnOriginWhosePlansNeverReadTheTableFails(): void
    {
        $plans = [self::ORIGIN => [
            $this->buildPlan(new TablePlan('subscription', 'ref', 'idx_subscription_user', ['user_id'], 40)),
        ]];

        self::assertSame(
            [self::ORIGIN . ' — entry: expected key idx_entry_feed_root, but no statement from the origin reads entry'],
            $this->pin()->collectViolations($plans),
        );
    }

    private function pin(): PlanPin
    {
        return new PlanPin(self::ORIGIN, 'entry', 'idx_entry_feed_root');
    }

    private function readEntry(?string $key): TablePlan
    {
        return new TablePlan('entry', $key === null ? 'ALL' : 'ref', $key, [], 120);
    }

    private function buildPlan(TablePlan $table): StatementPlan
    {
        return new StatementPlan([$table], false, false);
    }
}
