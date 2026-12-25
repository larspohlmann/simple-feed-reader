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
    #[TestWith([7, RuleAction::Label, 9, true], 'the rule itself')]
    #[TestWith([7, RuleAction::Mute, 0, true], 'the rule itself with another action')]
    #[TestWith([8, RuleAction::Label, 9, true], 'the same label')]
    #[TestWith([8, RuleAction::Label, 10, false], 'another label')]
    #[TestWith([8, RuleAction::Mute, 0, false], 'another action')]
    public function testOnlyTheRuleItselfAndThoseThatDoTheSameCanTakeOver(
        int $ruleId,
        RuleAction $action,
        int $actionTargetId,
        bool $canTakeOver,
    ): void {
        $withdrawn = new WithdrawnResultsModel(7, RuleAction::Label, 9, [], [21], false);

        self::assertSame($canTakeOver, $withdrawn->allowsTakeoverBy(
            new RuleModel($ruleId, 1, $action, RuleConditionKind::Words, 'tablet', null, $actionTargetId),
        ));
    }

    public function testAnotherMuteCanTakeOverFromAMute(): void
    {
        $withdrawn = new WithdrawnResultsModel(7, RuleAction::Mute, 0, [], [21], false);

        self::assertTrue($withdrawn->allowsTakeoverBy(self::buildMuteRule(8)));
    }

    public function testARuleThatKeptFeedsHasNothingNewInTheOthers(): void
    {
        $withdrawn = new WithdrawnResultsModel(7, RuleAction::Mute, 0, [3], [21], false);

        self::assertFalse($withdrawn->allowsTakeoverBy(self::buildMuteRule(7)));
        self::assertTrue($withdrawn->allowsTakeoverBy(self::buildMuteRule(8)));
    }

    public function testNoOtherRuleTakesOverWhereEachHasItsOwnResult(): void
    {
        $withdrawn = new WithdrawnResultsModel(7, RuleAction::Label, 9, [], [21], true);

        self::assertTrue($withdrawn->allowsTakeoverBy(self::buildLabelRule(7)));
        self::assertFalse($withdrawn->allowsTakeoverBy(self::buildLabelRule(8)));
    }

    private static function buildLabelRule(int $ruleId): RuleModel
    {
        return new RuleModel($ruleId, 1, RuleAction::Label, RuleConditionKind::Words, 'tablet', null, 9);
    }

    private static function buildMuteRule(int $ruleId): RuleModel
    {
        return new RuleModel($ruleId, 1, RuleAction::Mute, RuleConditionKind::Words, 'tablet', null);
    }
}
