<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule\Model;

use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Exception\InvalidSelectionException;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RuleDefinitionModelTest extends TestCase
{
    public function testALabelRuleNamesItsLabel(): void
    {
        self::assertSame(7, self::build(RuleAction::Label, 7)->labelId);
        self::assertNull(self::build(RuleAction::Mute, null)->labelId);
    }

    #[TestWith([RuleAction::Label, null])]
    #[TestWith([RuleAction::Mute, 7])]
    public function testActionAndLabelMustAgree(RuleAction $action, ?int $labelId): void
    {
        $this->expectException(InvalidSelectionException::class);

        self::build($action, $labelId);
    }

    public function testItIsTheSameOnlyWhenEveryPartIs(): void
    {
        $definition = self::build(RuleAction::Label, 7, '100');

        self::assertTrue($definition->isSameAs(self::build(RuleAction::Label, 7, ' 100 ')));
        self::assertFalse($definition->isSameAs(self::build(RuleAction::Label, 8, '100')));
        self::assertFalse($definition->isSameAs(self::build(RuleAction::Mute, null, '100')));
        self::assertFalse($definition->isSameAs(self::build(RuleAction::Label, 7, '1e2')));
        self::assertFalse($definition->isSameAs(
            self::build(RuleAction::Label, 7, '100', RuleConditionKind::Title),
        ));
    }

    private static function build(
        RuleAction $action,
        ?int $labelId,
        string $term = 'tablet',
        RuleConditionKind $kind = RuleConditionKind::Words,
    ): RuleDefinitionModel {
        return new RuleDefinitionModel(new RuleConditionModel($kind, $term), $action, $labelId);
    }
}
