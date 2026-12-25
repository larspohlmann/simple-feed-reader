<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule\Model;

use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Model\RuleModel;
use App\Service\Library\Rule\Model\WithdrawnResultsModel;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WithdrawnResultsModelTest extends TestCase
{
    #[TestWith([7, RuleAction::Mute, true], 'the rule itself')]
    #[TestWith([7, RuleAction::Label, true], 'the rule itself with another action')]
    #[TestWith([8, RuleAction::Mute, true], 'another mute')]
    #[TestWith([8, RuleAction::Label, false], 'a label rule')]
    public function testOnlyTheRuleItselfAndOtherMutesCanTakeOverFromAMute(
        int $ruleId,
        RuleAction $action,
        bool $canTakeOver,
    ): void {
        $withdrawn = new WithdrawnResultsModel(7, RuleAction::Mute, [], [21], false);

        self::assertSame($canTakeOver, $withdrawn->allowsTakeoverBy(self::buildRule($ruleId, $action)));
    }

    public function testARuleThatKeptFeedsHasNothingNewInTheOthers(): void
    {
        $withdrawn = new WithdrawnResultsModel(7, RuleAction::Mute, [3], [21], false);

        self::assertFalse($withdrawn->allowsTakeoverBy(self::buildRule(7, RuleAction::Mute)));
        self::assertTrue($withdrawn->allowsTakeoverBy(self::buildRule(8, RuleAction::Mute)));
    }

    public function testNoOtherRuleTakesOverWhereEachHasItsOwnResult(): void
    {
        $withdrawn = new WithdrawnResultsModel(7, RuleAction::Label, [], [21], true);

        self::assertTrue($withdrawn->allowsTakeoverBy(self::buildRule(7, RuleAction::Label)));
        self::assertFalse($withdrawn->allowsTakeoverBy(self::buildRule(8, RuleAction::Label)));
    }

    private static function buildRule(int $ruleId, RuleAction $action): RuleModel
    {
        return new RuleModel($ruleId, 1, $action, RuleConditionKind::Words, 'tablet', null);
    }
}
