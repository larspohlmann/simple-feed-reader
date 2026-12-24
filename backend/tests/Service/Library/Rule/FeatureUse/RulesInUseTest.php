<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule\FeatureUse;

use App\Entity\Rule;
use App\Enum\PlannedTask;
use App\Enum\RuleConditionKind;
use App\Repository\RuleRepository;
use App\Service\Library\Rule\FeatureUse\RulesInUse;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;

final class RulesInUseTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    public function testNamesTheRulesTask(): void
    {
        self::assertSame([PlannedTask::Rules], $this->check()->plannedTasks());
    }

    public function testRulesAreNotInUseWithoutARule(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testRulesAreInUseForARuleStillBackfilling(): void
    {
        $rule = $this->persistRule($this->user('muted@example.test'), RuleConditionKind::Words, 'Bayern');
        $rule->startBackfill();
        $rule->fixBackfillCeiling(10);
        $this->entityManager->flush();

        self::assertTrue($this->check()->isInUse());
    }

    public function testRulesAreInUseOnceEveryRuleCaughtUp(): void
    {
        $rule = $this->persistRule($this->user('muted-done@example.test'), RuleConditionKind::Words, 'Bayern');
        $rule->startBackfill();
        $rule->fixBackfillCeiling(10);
        $rule->advanceMatchedUpTo(10);
        $this->entityManager->flush();

        self::assertTrue($this->check()->isInUse());
    }

    private function check(): RulesInUse
    {
        $rules = $this->entityManager->getRepository(Rule::class);
        self::assertInstanceOf(RuleRepository::class, $rules);

        return new RulesInUse($rules);
    }
}
