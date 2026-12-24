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
    #[TestWith([7, RuleAction::Mute, null, true], 'the rule itself with another action')]
    #[TestWith([8, RuleAction::Label, 9, true], 'the same label')]
    #[TestWith([8, RuleAction::Label, 10, false], 'another label')]
    #[TestWith([8, RuleAction::Mute, null, false], 'another action')]
    public function testOnlyTheRuleItselfAndThoseThatDoTheSameCanTakeOver(
        int $ruleId,
        RuleAction $action,
        ?int $labelId,
        bool $canTakeOver,
    ): void {
        $withdrawn = new WithdrawnResultsModel(7, RuleAction::Label, 9, [21]);

        self::assertSame($canTakeOver, $withdrawn->allowsTakeoverBy(
            new RuleModel($ruleId, 1, $action, RuleConditionKind::Words, 'tablet', null, $labelId),
        ));
    }

    public function testAnotherMuteCanTakeOverFromAMute(): void
    {
        $withdrawn = new WithdrawnResultsModel(7, RuleAction::Mute, null, [21]);

        self::assertTrue($withdrawn->allowsTakeoverBy(
            new RuleModel(8, 1, RuleAction::Mute, RuleConditionKind::Words, 'tablet', null),
        ));
    }
}
