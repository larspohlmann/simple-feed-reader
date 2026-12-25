<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule;

use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Service\Library\Rule\Model\WithdrawnResultsModel;
use App\Service\Library\Rule\RuleActions;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\RecordingRuleActionHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

final class RuleActionsTest extends KernelTestCase
{
    use AssignsEntityIds;

    private RecordingRuleActionHandler $muting;
    private RecordingRuleActionHandler $labelling;
    private RuleActions $actions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->muting = new RecordingRuleActionHandler(
            storedCount: 2,
            withdrawnIds: [21, 22],
            countsByRule: [1 => 4, 3 => 1],
        );
        $this->labelling = new RecordingRuleActionHandler(
            storedCount: 5,
            withdrawnIds: [99],
            countsByRule: [2 => 6],
            resultPerRule: true,
        );
        $this->actions = new RuleActions(new ServiceLocator([
            RuleAction::Mute->value => fn (): RecordingRuleActionHandler => $this->muting,
            RuleAction::Label->value => fn (): RecordingRuleActionHandler => $this->labelling,
        ]));
    }

    public function testMatchesGoToTheHandlerOfTheirActionInOneCall(): void
    {
        $matches = [self::buildMuteMatch(ruleId: 1, entryId: 21), self::buildMuteMatch(ruleId: 2, entryId: 22)];

        self::assertSame(2, $this->actions->apply($matches));

        self::assertSame([['apply', $matches]], $this->muting->calls);
        self::assertSame([], $this->labelling->calls);
    }

    public function testAMixedListIsSplitByActionInItsOrder(): void
    {
        $mutes = [
            self::buildMuteMatch(ruleId: 1, entryId: 21),
            self::buildMuteMatch(ruleId: 4, entryId: 21),
            self::buildMuteMatch(ruleId: 1, entryId: 22),
        ];
        $labels = [
            self::buildLabelMatch(ruleId: 2, entryId: 21),
            self::buildLabelMatch(ruleId: 3, entryId: 21),
            self::buildLabelMatch(ruleId: 2, entryId: 22),
        ];

        self::assertSame(7, $this->actions->apply(
            [$mutes[0], $labels[0], $labels[1], $mutes[1], $mutes[2], $labels[2]],
        ));

        self::assertSame([['apply', $mutes]], $this->muting->calls);
        self::assertSame([['apply', $labels]], $this->labelling->calls);
    }

    public function testCountsOfAllHandlersAreMergedByRule(): void
    {
        $counts = $this->actions->countByRule(8);

        ksort($counts);
        self::assertSame([1 => 4, 2 => 6, 3 => 1], $counts);
        self::assertSame([['countByRule', 8]], $this->muting->calls);
        self::assertSame([['countByRule', 8]], $this->labelling->calls);
    }

    public function testTheCountOfOneRuleAsksOnlyItsOwnHandler(): void
    {
        self::assertSame(4, $this->actions->countForRule(self::buildMuteRule(1)));
        self::assertSame(0, $this->actions->countForRule(self::buildMuteRule(2)));

        self::assertSame([], $this->labelling->calls);
    }

    public function testNoMatchReachesNoHandler(): void
    {
        self::assertSame(0, $this->actions->apply([]));

        self::assertSame([], $this->muting->calls);
        self::assertSame([], $this->labelling->calls);
    }

    public function testWithdrawAsksOnlyTheRulesOwnHandler(): void
    {
        self::assertEquals(
            new WithdrawnResultsModel(7, RuleAction::Mute, [3], [21, 22], false),
            $this->actions->withdraw(self::buildMuteRule(7), [3]),
        );

        self::assertSame([['withdraw', 7, [3]]], $this->muting->calls);
        self::assertSame([], $this->labelling->calls);
    }

    public function testReleaseAsksOnlyTheRulesOwnHandler(): void
    {
        self::assertEquals(
            new WithdrawnResultsModel(7, RuleAction::Label, [], [99], true),
            $this->actions->release(self::buildLabelRule(7)),
        );

        self::assertSame([['release', 7]], $this->labelling->calls);
        self::assertSame([], $this->muting->calls);
    }

    public function testTheWithdrawnResultsSayWhetherEachRuleHasItsOwn(): void
    {
        self::assertTrue($this->actions->withdraw(self::buildLabelRule(7), [])->hasResultPerRule);
    }

    public function testForgetEntriesReachesEveryHandler(): void
    {
        $this->actions->forgetEntries([21, 22]);

        self::assertSame([['forgetEntries', [21, 22]]], $this->muting->calls);
        self::assertSame([['forgetEntries', [21, 22]]], $this->labelling->calls);
    }

    public function testForgetFeedsReachesEveryHandler(): void
    {
        $this->actions->forgetFeeds(1, [3, 4]);

        self::assertSame([['forgetFeeds', 1, [3, 4]]], $this->muting->calls);
        self::assertSame([['forgetFeeds', 1, [3, 4]]], $this->labelling->calls);
    }

    /** A locator fails only at runtime where a `match` would fail PHPStan. */
    public function testEveryActionHasAHandlerInTheContainer(): void
    {
        $actions = self::getContainer()->get(RuleActions::class);
        self::assertInstanceOf(RuleActions::class, $actions);
        $handlers = new \ReflectionProperty(RuleActions::class, 'handlers')->getValue($actions);
        self::assertInstanceOf(ServiceCollectionInterface::class, $handlers);

        self::assertEqualsCanonicalizing(
            array_column(RuleAction::cases(), 'value'),
            array_keys($handlers->getProvidedServices()),
        );
    }

    private static function buildMuteMatch(int $ruleId, int $entryId): RuleMatchModel
    {
        return new RuleMatchModel(
            new RuleModel($ruleId, 1, RuleAction::Mute, RuleConditionKind::Words, 'tablet', null),
            $entryId,
        );
    }

    private static function buildLabelMatch(int $ruleId, int $entryId): RuleMatchModel
    {
        return new RuleMatchModel(
            new RuleModel($ruleId, 1, RuleAction::Label, RuleConditionKind::Words, 'tablet', null, 9),
            $entryId,
        );
    }

    private static function buildLabelRule(int $id): Rule
    {
        $createdAt = new \DateTimeImmutable('2026-11-29 12:00:00');
        $user = self::withId(new User('labeller@example.com', $createdAt), 1);
        $label = self::withId(new Label($user, 'Work'), 9);

        return self::withId(new Rule(
            $user,
            RuleAction::Label,
            RuleConditionKind::Words,
            'tablet',
            'tablet',
            $createdAt,
            $label,
        ), $id);
    }

    private static function buildMuteRule(int $id): Rule
    {
        $createdAt = new \DateTimeImmutable('2026-11-29 12:00:00');

        return self::withId(new Rule(
            self::withId(new User('muter@example.com', $createdAt), 1),
            RuleAction::Mute,
            RuleConditionKind::Words,
            'tablet',
            'tablet',
            $createdAt,
        ), $id);
    }
}
