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
            ['filesort on a request reading entry'],
            $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan),
        );
        self::assertSame([], $this->rules()->violations(ScenarioKind::Background, 'Some::origin', $plan));
    }

    public function testATemporaryTableOnARequestReadingEntryIsAViolation(): void
    {
        $plan = new StatementPlan([new TablePlan('entry', 'ref', 'k', ['feed_id'], 5)], false, true);

        self::assertSame(
            ['temporary table on a request reading entry'],
            $this->rules()->violations(ScenarioKind::Request, 'Some::origin', $plan),
        );
    }

    public function testASortOnARequestNotReadingEntryIsNotAViolation(): void
    {
        $plan = new StatementPlan([new TablePlan('feed', 'ref', 'k', ['id'], 5)], true, true);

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
