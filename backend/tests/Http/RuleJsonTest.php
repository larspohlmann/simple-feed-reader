<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Http\RuleJson;
use PHPUnit\Framework\TestCase;

final class RuleJsonTest extends TestCase
{
    public function testOneShapesTheRuleWithItsCountAndMatchingState(): void
    {
        $rule = $this->rule(RuleConditionKind::Words, 'Bayern');
        $this->giveId($rule, 11);
        $rule->startBackfill();
        $rule->fixBackfillCeiling(5);

        self::assertSame(
            [
                'id' => 11,
                'kind' => 'words',
                'term' => 'Bayern',
                'allFeeds' => true,
                'subscriptionIds' => [],
                'action' => ['type' => 'mute'],
                'matchCount' => 7,
                'matching' => true,
                'progress' => 0.25,
                'includeInDigest' => false,
            ],
            RuleJson::one($rule, 7, 0.25),
        );
    }

    public function testAMatchedRuleIsNoLongerMatching(): void
    {
        $rule = $this->rule(RuleConditionKind::Account, 'jane@mastodon.social');
        $this->giveId($rule, 12);
        $rule->startBackfill();
        $rule->fixBackfillCeiling(5);
        $rule->advanceMatchedUpTo(5);

        $shaped = RuleJson::one($rule, 0, null);

        self::assertSame('account', $shaped['kind']);
        self::assertFalse($shaped['matching']);
        self::assertNull($shaped['progress']);
    }

    public function testListKeepsTheOrderAndTakesEachCountByRuleId(): void
    {
        $first = $this->rule(RuleConditionKind::Words, 'one');
        $second = $this->rule(RuleConditionKind::Words, 'two');
        $this->giveId($first, 3);
        $this->giveId($second, 4);

        $shaped = RuleJson::list([$first, $second], [4 => 9], [3 => 0.5]);

        self::assertSame(
            [
                [
                    'id' => 3,
                    'kind' => 'words',
                    'term' => 'one',
                    'allFeeds' => true,
                    'subscriptionIds' => [],
                    'action' => ['type' => 'mute'],
                    'matchCount' => 0,
                    'matching' => false,
                    'progress' => 0.5,
                    'includeInDigest' => false,
                ],
                [
                    'id' => 4,
                    'kind' => 'words',
                    'term' => 'two',
                    'allFeeds' => true,
                    'subscriptionIds' => [],
                    'action' => ['type' => 'mute'],
                    'matchCount' => 9,
                    'matching' => false,
                    'progress' => null,
                    'includeInDigest' => false,
                ],
            ],
            $shaped['rules'],
        );
    }

    public function testALabelRuleNamesItsLabel(): void
    {
        $user = new User('json@example.com', new \DateTimeImmutable('2026-11-29'));
        $label = new Label($user, 'Politics');
        new \ReflectionProperty(Label::class, 'id')->setValue($label, 2);
        $rule = new Rule(
            $user,
            RuleAction::Label,
            RuleConditionKind::Words,
            'climate*',
            'climate*',
            new \DateTimeImmutable('2026-11-29'),
            $label,
        );
        $this->giveId($rule, 14);

        self::assertSame(['type' => 'label', 'labelId' => 2], RuleJson::one($rule, 0, null)['action']);
    }

    public function testARestrictedRuleNamesItsSubscriptionsLowestIdFirst(): void
    {
        $rule = $this->rule(RuleConditionKind::Words, 'Bayern');
        $this->giveId($rule, 13);
        $rule->restrictToSubscriptions([$this->subscription(8)]);
        $rule->restrictToSubscriptions([$this->subscription(2), ...$rule->getSubscriptions()]);

        $shaped = RuleJson::one($rule, 0, null);

        self::assertFalse($shaped['allFeeds']);
        self::assertSame([2, 8], $shaped['subscriptionIds']);
    }

    private function subscription(int $id): Subscription
    {
        $subscription = new Subscription(
            new User('json@example.com', new \DateTimeImmutable('2026-11-29')),
            new Feed('https://json.example/feed.xml'),
            new \DateTimeImmutable('2026-11-29'),
        );
        new \ReflectionProperty(Subscription::class, 'id')->setValue($subscription, $id);

        return $subscription;
    }

    private function rule(RuleConditionKind $kind, string $text): Rule
    {
        return new Rule(
            new User('json@example.com', new \DateTimeImmutable('2026-11-29')),
            RuleAction::Mute,
            $kind,
            $text,
            strtolower($text),
            new \DateTimeImmutable('2026-11-29'),
        );
    }

    private function giveId(Rule $rule, int $id): void
    {
        new \ReflectionProperty(Rule::class, 'id')->setValue($rule, $id);
    }
}
