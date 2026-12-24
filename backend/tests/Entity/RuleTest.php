<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use PHPUnit\Framework\TestCase;

final class RuleTest extends TestCase
{
    public function testANewRuleAppliesToAllFeeds(): void
    {
        $rule = $this->buildRule();

        self::assertTrue($rule->isForAllFeeds());
        self::assertSame([], $rule->getSubscriptions());
    }

    public function testRestrictingReplacesTheChosenFeeds(): void
    {
        $rule = $this->buildRule();
        $first = $this->buildSubscription('https://a.example.com/feed');
        $second = $this->buildSubscription('https://b.example.com/feed');
        $third = $this->buildSubscription('https://c.example.com/feed');

        $rule->restrictToSubscriptions([$first, $second]);
        $rule->restrictToSubscriptions([$second, $third]);

        self::assertFalse($rule->isForAllFeeds());
        self::assertSame([$second, $third], $rule->getSubscriptions());
    }

    public function testARestrictionWithoutFeedsIsNotAllFeeds(): void
    {
        $rule = $this->buildRule();

        $rule->restrictToSubscriptions([]);

        self::assertFalse($rule->isForAllFeeds());
        self::assertSame([], $rule->getSubscriptions());
    }

    public function testApplyingToAllFeedsForgetsTheChosenOnes(): void
    {
        $rule = $this->buildRule();
        $rule->restrictToSubscriptions([$this->buildSubscription('https://a.example.com/feed')]);

        $rule->applyToAllFeeds();

        self::assertTrue($rule->isForAllFeeds());
        self::assertSame([], $rule->getSubscriptions());
    }

    public function testAddingAFeedKeepsTheChosenOnesAndNamesNoneTwice(): void
    {
        $rule = $this->buildRule();
        $first = $this->buildSubscription('https://a.example.com/feed');
        $second = $this->buildSubscription('https://b.example.com/feed');
        $rule->restrictToSubscriptions([$first]);

        $rule->addSubscription($second);
        $rule->addSubscription($second);

        self::assertSame([$first, $second], $rule->getSubscriptions());
    }

    public function testRedefiningTakesEveryPartOfTheDefinitionAndNothingElse(): void
    {
        $rule = $this->buildRule();
        $rule->restrictToSubscriptions([$this->buildSubscription('https://a.example.com/feed')]);
        $rule->startBackfill();
        $rule->fixBackfillCeiling(9);
        $label = new Label($rule->getUser(), 'Later');
        new \ReflectionProperty($label, 'id')->setValue($label, 7);

        $rule->redefine(new Rule(
            $rule->getUser(),
            RuleAction::Label,
            RuleConditionKind::Title,
            'Hamburg',
            'hamburg',
            new \DateTimeImmutable('2026-12-24 12:00:00'),
            $label,
        ));

        self::assertSame(RuleAction::Label, $rule->getAction());
        self::assertSame($label, $rule->getLabel());
        self::assertSame(RuleConditionKind::Title, $rule->getKind());
        self::assertSame('Hamburg', $rule->getTerm());
        self::assertSame('hamburg', $rule->getNormalizedTerm());
        self::assertSame('2026-11-29 12:00:00', $rule->getCreatedAt()->format('Y-m-d H:i:s'));
        self::assertCount(1, $rule->getSubscriptions());
        self::assertSame(9, $rule->getBackfillCeilingEntryId());
    }

    public function testAPassStaysOpenUntilItsCeilingIsFixed(): void
    {
        $rule = $this->buildRule();
        $rule->advanceMatchedUpTo(4);

        $rule->startBackfill();

        self::assertTrue($rule->hasOpenBackfillCeiling());
        self::assertTrue($rule->isBackfilling());
        self::assertSame(0, $rule->getMatchedUpToEntryId());

        $rule->fixBackfillCeiling(0);

        self::assertFalse($rule->hasOpenBackfillCeiling());
        self::assertFalse($rule->isBackfilling());
    }

    private function buildRule(): Rule
    {
        return new Rule(
            new User('mute-term@example.com', new \DateTimeImmutable('2026-11-29 10:00:00')),
            RuleAction::Mute,
            RuleConditionKind::Words,
            'Bayern',
            'bayern',
            new \DateTimeImmutable('2026-11-29 12:00:00'),
        );
    }

    private function buildSubscription(string $url): Subscription
    {
        return new Subscription(
            new User('mute-term@example.com', new \DateTimeImmutable('2026-11-29 10:00:00')),
            new Feed($url),
            new \DateTimeImmutable('2026-11-29 11:00:00'),
        );
    }
}
