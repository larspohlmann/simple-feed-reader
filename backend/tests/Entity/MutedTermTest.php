<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Feed;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use PHPUnit\Framework\TestCase;

final class MutedTermTest extends TestCase
{
    public function testANewTermAppliesToAllFeeds(): void
    {
        $term = $this->buildTerm();

        self::assertTrue($term->isForAllFeeds());
        self::assertSame([], $term->getSubscriptions());
    }

    public function testRestrictingReplacesTheChosenFeeds(): void
    {
        $term = $this->buildTerm();
        $first = $this->buildSubscription('https://a.example.com/feed');
        $second = $this->buildSubscription('https://b.example.com/feed');
        $third = $this->buildSubscription('https://c.example.com/feed');

        $term->restrictToSubscriptions([$first, $second]);
        $term->restrictToSubscriptions([$second, $third]);

        self::assertFalse($term->isForAllFeeds());
        self::assertSame([$second, $third], $term->getSubscriptions());
    }

    public function testARestrictionWithoutFeedsIsNotAllFeeds(): void
    {
        $term = $this->buildTerm();

        $term->restrictToSubscriptions([]);

        self::assertFalse($term->isForAllFeeds());
        self::assertSame([], $term->getSubscriptions());
    }

    public function testApplyingToAllFeedsForgetsTheChosenOnes(): void
    {
        $term = $this->buildTerm();
        $term->restrictToSubscriptions([$this->buildSubscription('https://a.example.com/feed')]);

        $term->applyToAllFeeds();

        self::assertTrue($term->isForAllFeeds());
        self::assertSame([], $term->getSubscriptions());
    }

    public function testAddingAFeedKeepsTheChosenOnesAndNamesNoneTwice(): void
    {
        $term = $this->buildTerm();
        $first = $this->buildSubscription('https://a.example.com/feed');
        $second = $this->buildSubscription('https://b.example.com/feed');
        $term->restrictToSubscriptions([$first]);

        $term->addSubscription($second);
        $term->addSubscription($second);

        self::assertSame([$first, $second], $term->getSubscriptions());
    }

    private function buildTerm(): MutedTerm
    {
        return new MutedTerm(
            new User('mute-term@example.com', new \DateTimeImmutable('2026-11-29 10:00:00')),
            MutedTermKind::Words,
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
