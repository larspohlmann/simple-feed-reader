<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\Feed;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Http\MutedTermJson;
use PHPUnit\Framework\TestCase;

final class MutedTermJsonTest extends TestCase
{
    public function testOneShapesTheRuleWithItsCountAndBackfillState(): void
    {
        $rule = $this->rule(RuleConditionKind::Words, 'Bayern');
        $this->giveId($rule, 11);
        $rule->startBackfillUpTo(5);

        self::assertSame(
            [
                'id' => 11,
                'kind' => 'words',
                'term' => 'Bayern',
                'mutedCount' => 7,
                'backfilling' => true,
                'allFeeds' => true,
                'subscriptionIds' => [],
            ],
            MutedTermJson::one($rule, 7),
        );
    }

    public function testAMatchedRuleIsNoLongerBackfilling(): void
    {
        $rule = $this->rule(RuleConditionKind::Account, 'jane@mastodon.social');
        $this->giveId($rule, 12);
        $rule->startBackfillUpTo(5);
        $rule->advanceMatchedUpTo(5);

        $shaped = MutedTermJson::one($rule, 0);

        self::assertSame('account', $shaped['kind']);
        self::assertFalse($shaped['backfilling']);
    }

    public function testListKeepsTheOrderAndTakesEachCountByRuleId(): void
    {
        $first = $this->rule(RuleConditionKind::Words, 'one');
        $second = $this->rule(RuleConditionKind::Words, 'two');
        $this->giveId($first, 3);
        $this->giveId($second, 4);

        $shaped = MutedTermJson::list([$first, $second], [4 => 9]);

        self::assertSame(
            [
                [
                    'id' => 3,
                    'kind' => 'words',
                    'term' => 'one',
                    'mutedCount' => 0,
                    'backfilling' => false,
                    'allFeeds' => true,
                    'subscriptionIds' => [],
                ],
                [
                    'id' => 4,
                    'kind' => 'words',
                    'term' => 'two',
                    'mutedCount' => 9,
                    'backfilling' => false,
                    'allFeeds' => true,
                    'subscriptionIds' => [],
                ],
            ],
            $shaped['terms'],
        );
    }

    public function testARestrictedRuleNamesItsSubscriptionsLowestIdFirst(): void
    {
        $rule = $this->rule(RuleConditionKind::Words, 'Bayern');
        $this->giveId($rule, 13);
        $rule->restrictToSubscriptions([$this->subscription(8)]);
        $rule->restrictToSubscriptions([$this->subscription(2), ...$rule->getSubscriptions()]);

        $shaped = MutedTermJson::one($rule, 0);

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
