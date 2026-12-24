<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Feed;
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
