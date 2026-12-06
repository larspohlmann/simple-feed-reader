<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class HardRulesTest extends TestCase
{
    public function testAFullScanOfALargeTableIsAViolation(): void
    {
        $plan = PlanFixtures::plan('full-scan');

        self::assertSame(
            ['full scan of entry'],
            $this->rules()->violations(ScenarioKind::Background, 'Some::origin', $plan),
        );
    }

    public function testTheTargetOfAnInsertSelectIsNotAFullScan(): void
    {
        self::assertSame([], $this->rules()->violations(
            ScenarioKind::Background,
            'Some::origin',
            PlanFixtures::plan('insert-select-target'),
        ));
        self::assertSame([], $this->rules()->violations(
            ScenarioKind::Background,
            'Some::origin',
            PlanFixtures::plan('insert-select-grouped'),
        ));
    }

    public function testAFullScanOfADeleteTargetIsStillAViolation(): void
    {
        self::assertSame(
            ['full scan of trending_story_entry'],
            $this->rules()->violations(ScenarioKind::Background, 'Some::origin', PlanFixtures::plan('delete-target')),
        );
    }

    public function testATableCheckedForARangePerRowIsNotAFullScan(): void
    {
        self::assertSame(
            [],
            $this->rules()->violations(ScenarioKind::Background, 'Some::origin', PlanFixtures::plan('range-checked')),
        );
    }

    public function testAFullScanOfASmallTableIsNot(): void
    {
        $plan = new StatementPlan([new TablePlan('feed', 'ALL', null, [], 40)], false, false);

        self::assertSame([], $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan));
    }

    public function testFilesortCountsOnlyForRequests(): void
    {
        $plan = PlanFixtures::plan('entry-list-page');

        self::assertSame(
            ['filesort over ~76,758 rows on a request reading entry'],
            $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan),
        );
        self::assertSame([], $this->rules()->violations(ScenarioKind::Background, 'Some::origin', $plan));
    }

    public function testAFilesortOfExactlyTenThousandRowsPasses(): void
    {
        $plan = new StatementPlan([new TablePlan('entry', 'ref', 'k', ['feed_id'], 5)], true, false, 10_000);

        self::assertSame([], $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan));
    }

    public function testAFilesortOverTenThousandRowsFails(): void
    {
        $plan = new StatementPlan([new TablePlan('entry', 'ref', 'k', ['feed_id'], 5)], true, false, 10_001);

        self::assertSame(
            ['filesort over ~10,001 rows on a request reading entry'],
            $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan),
        );
    }

    public function testATemporaryTableOfExactlyTenThousandRowsPasses(): void
    {
        $plan = new StatementPlan([new TablePlan('entry', 'ref', 'k', ['feed_id'], 5)], false, true, 0, 10_000);

        self::assertSame([], $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan));
    }

    public function testATemporaryTableOverTenThousandRowsFails(): void
    {
        $plan = new StatementPlan([new TablePlan('entry', 'ref', 'k', ['feed_id'], 5)], false, true, 0, 10_001);

        self::assertSame(
            ['temporary table over ~10,001 rows on a request reading entry'],
            $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan),
        );
    }

    public function testAFilesortOverEntryVolumeFailsWhileASmallTemporaryTableBesideItDoesNot(): void
    {
        $plan = new StatementPlan([new TablePlan('entry', 'ref', 'k', ['feed_id'], 5)], true, true, 50_000, 12);

        self::assertSame(
            ['filesort over ~50,000 rows on a request reading entry'],
            $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan),
        );
    }

    public function testASortOverARealEntryVolumePlanFails(): void
    {
        $expected = [
            'filesort over ~24,862 rows on a request reading entry',
            'temporary table over ~24,862 rows on a request reading entry',
        ];

        foreach (['liked-list', 'search-common-word'] as $name) {
            self::assertSame(
                $expected,
                $this->rules()->violations(ScenarioKind::Request, 'Some::origin', PlanFixtures::plan($name)),
                $name,
            );
        }
    }

    public function testASortWithNoEstimateFails(): void
    {
        $unknown = StatementPlan::UNKNOWN_INPUT_ROWS;
        $plan = new StatementPlan([new TablePlan('entry', 'ref', 'k', ['feed_id'], 5)], true, true, $unknown, $unknown);

        self::assertSame(
            [
                'filesort over an unknown number of rows on a request reading entry',
                'temporary table over an unknown number of rows on a request reading entry',
            ],
            $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan),
        );
    }

    public function testASortOverABoundedSetPasses(): void
    {
        foreach (['labels-by-entry-ids', 'viewed-story-ids', 'for-you-items', 'saved-search-members-all'] as $name) {
            self::assertSame(
                [],
                $this->rules()->violations(ScenarioKind::Request, 'Some::origin', PlanFixtures::plan($name)),
                $name,
            );
        }
    }

    public function testASortOnARequestNotReadingEntryIsNotAViolation(): void
    {
        $plan = new StatementPlan([new TablePlan('feed', 'ref', 'k', ['id'], 5)], true, true, 50_000, 50_000);

        self::assertSame([], $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan));
    }

    public function testAnAllowedOriginIsNotReported(): void
    {
        $rules = new HardRules(new AllowList([
            ['origin' => 'Some::origin', 'rule' => 'full-scan', 'reason' => 'inherent', 'issue' => '#2755'],
        ]));
        $plan = PlanFixtures::plan('full-scan');

        self::assertSame([], $rules->violations(ScenarioKind::Background, 'Some::origin', $plan));
        self::assertSame(['full scan of entry'], $rules->violations(ScenarioKind::Background, 'Other::origin', $plan));
    }

    private function rules(): HardRules
    {
        return new HardRules(new AllowList());
    }
}
