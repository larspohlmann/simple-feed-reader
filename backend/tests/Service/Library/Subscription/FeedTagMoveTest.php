<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Subscription;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Exception\InvalidSelectionException;
use App\Service\Library\Subscription\FeedTagMove;
use App\Service\Library\Subscription\Model\FeedMoveModel;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\TagJoins;

final class FeedTagMoveTest extends DbTestCase
{
    use SeedsUsers;

    public function testInsertsAtIndexAndShiftsTheTargetTagsFeedsDown(): void
    {
        $user = $this->user('inserter@example.com');
        $news = $this->tag($user, 'News');
        $tech = $this->tag($user, 'Tech');
        $ahead = $this->taggedSubscription($user, 'https://x.example.com/rss', [[$tech, 0]]);
        $behind = $this->taggedSubscription($user, 'https://y.example.com/rss', [[$tech, 1]]);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), $tech->requireId(), 1));
        $this->entityManager->flush();

        self::assertSame(0, TagJoins::positionOf($ahead, $tech));
        self::assertSame(1, TagJoins::positionOf($moved, $tech));
        self::assertSame(2, TagJoins::positionOf($behind, $tech));
        self::assertSame(['Tech'], $this->tagNames($moved));
    }

    public function testAppendsWhenNoPositionIsGiven(): void
    {
        $user = $this->user('appender@example.com');
        $news = $this->tag($user, 'News');
        $tech = $this->tag($user, 'Tech');
        $this->taggedSubscription($user, 'https://x.example.com/rss', [[$tech, 0]]);
        $this->taggedSubscription($user, 'https://y.example.com/rss', [[$tech, 1]]);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), $tech->requireId()));
        $this->entityManager->flush();

        self::assertSame(2, TagJoins::positionOf($moved, $tech));
    }

    public function testRepositionsAFeedAlreadyInTheTargetTagWithoutDuplicating(): void
    {
        $user = $this->user('deduper@example.com');
        $news = $this->tag($user, 'News');
        $tech = $this->tag($user, 'Tech');
        $ahead = $this->taggedSubscription($user, 'https://x.example.com/rss', [[$tech, 0]]);
        $behind = $this->taggedSubscription($user, 'https://y.example.com/rss', [[$tech, 1]]);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0], [$tech, 2]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), $tech->requireId(), 0));
        $this->entityManager->flush();

        self::assertSame(0, TagJoins::positionOf($moved, $tech));
        self::assertSame(1, TagJoins::positionOf($ahead, $tech));
        self::assertSame(2, TagJoins::positionOf($behind, $tech));
        self::assertSame(['Tech'], $this->tagNames($moved));
    }

    public function testRemovesTheSourceTag(): void
    {
        $user = $this->user('remover@example.com');
        $news = $this->tag($user, 'News');
        $tech = $this->tag($user, 'Tech');
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), $tech->requireId(), 0));
        $this->entityManager->flush();

        self::assertSame(['Tech'], $this->tagNames($moved));
    }

    public function testPlacesInTheUntaggedListAtIndexWhenTheLastTagIsRemoved(): void
    {
        $user = $this->user('untagger@example.com');
        $news = $this->tag($user, 'News');
        $first = $this->untaggedSubscription($user, 'https://a.example.com/rss', 0);
        $second = $this->untaggedSubscription($user, 'https://b.example.com/rss', 1);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), null, 1));
        $this->entityManager->flush();

        self::assertTrue($moved->getTags()->isEmpty());
        self::assertSame(0, $first->getPosition());
        self::assertSame(1, $moved->getPosition());
        self::assertSame(2, $second->getPosition());
    }

    public function testTheTargetTagsFeedsKeepTheirPositionOrderNotTheirCreationOrder(): void
    {
        $user = $this->user('tag-order@example.com');
        $news = $this->tag($user, 'News');
        $tech = $this->tag($user, 'Tech');
        $late = $this->taggedSubscription($user, 'https://late.example.com/rss', [[$tech, 1]]);
        $early = $this->taggedSubscription($user, 'https://early.example.com/rss', [[$tech, 0]]);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), $tech->requireId(), 1));
        $this->entityManager->flush();

        self::assertSame(0, TagJoins::positionOf($early, $tech));
        self::assertSame(1, TagJoins::positionOf($moved, $tech));
        self::assertSame(2, TagJoins::positionOf($late, $tech));
    }

    public function testTheUntaggedFeedsKeepTheirPositionOrderNotTheirCreationOrder(): void
    {
        $user = $this->user('untagged-order@example.com');
        $news = $this->tag($user, 'News');
        $late = $this->untaggedSubscription($user, 'https://late.example.com/rss', 1);
        $early = $this->untaggedSubscription($user, 'https://early.example.com/rss', 0);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), null, 1));
        $this->entityManager->flush();

        self::assertSame(0, $early->getPosition());
        self::assertSame(1, $moved->getPosition());
        self::assertSame(2, $late->getPosition());
    }

    public function testADropOnTheUntaggedListIsPlacedAmongTheFeedsWithoutANetwork(): void
    {
        $user = $this->user('network-untagged@example.com');
        $news = $this->tag($user, 'News');
        $first = $this->untaggedSubscription($user, 'https://a.example.com/rss', 0);
        $bluesky = $this->untaggedSubscription($user, 'https://bsky.app/profile/ada.example.com/rss', 1);
        $bluesky->getFeed()->classifyAs(SocialNetwork::Bluesky);
        $second = $this->untaggedSubscription($user, 'https://b.example.com/rss', 2);
        $third = $this->untaggedSubscription($user, 'https://c.example.com/rss', 3);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), null, 2));
        $this->entityManager->flush();

        $plain = [$first, $second, $third, $moved];
        usort(
            $plain,
            static fn (Subscription $left, Subscription $right): int
                => $left->getPosition() <=> $right->getPosition(),
        );
        self::assertSame([$first, $second, $moved, $third], $plain);
    }

    public function testADropPositionOnTheUntaggedListCountsBelowThePinnedSavedArticles(): void
    {
        $user = $this->user('saved-pin@example.com');
        $news = $this->tag($user, 'News');
        $first = $this->untaggedSubscription($user, 'https://a.example.com/rss', 0);
        $second = $this->untaggedSubscription($user, 'https://b.example.com/rss', 1);
        $third = $this->untaggedSubscription($user, 'https://c.example.com/rss', 2);
        $saved = $this->untaggedSubscription($user, 'https://saved.example.com/rss', 3);
        $saved->getFeed()->setSourceFormat(SourceFormat::SAVED);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), null, 1));
        $this->entityManager->flush();

        self::assertSame(
            [0, 1, 2, 3],
            [$first->getPosition(), $moved->getPosition(), $second->getPosition(), $third->getPosition()],
        );
        self::assertSame(3, $saved->getPosition());
    }

    public function testClampsAPositionBeyondTheListToTheEnd(): void
    {
        $user = $this->user('clamper@example.com');
        $news = $this->tag($user, 'News');
        $tech = $this->tag($user, 'Tech');
        $this->taggedSubscription($user, 'https://x.example.com/rss', [[$tech, 0]]);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$news, 0]]);

        $this->move($moved, new FeedMoveModel($news->requireId(), $tech->requireId(), 99));
        $this->entityManager->flush();

        self::assertSame(1, TagJoins::positionOf($moved, $tech));
    }

    public function testDoesNothingWhenTheSourceAndTargetAreTheSameTag(): void
    {
        $user = $this->user('same@example.com');
        $tech = $this->tag($user, 'Tech');
        $this->taggedSubscription($user, 'https://x.example.com/rss', [[$tech, 0]]);
        $moved = $this->taggedSubscription($user, 'https://m.example.com/rss', [[$tech, 1]]);

        $this->move($moved, new FeedMoveModel($tech->requireId(), $tech->requireId(), 0));
        $this->entityManager->flush();

        self::assertSame(1, TagJoins::positionOf($moved, $tech));
        self::assertSame(['Tech'], $this->tagNames($moved));
    }

    public function testRejectsATagTheUserDoesNotOwn(): void
    {
        $user = $this->user('owner@example.com');
        $stranger = $this->user('stranger@example.com');
        $foreignTag = $this->tag($stranger, 'Theirs');
        $moved = $this->untaggedSubscription($user, 'https://m.example.com/rss', 0);

        $this->expectException(InvalidSelectionException::class);
        $this->move($moved, new FeedMoveModel(null, $foreignTag->requireId(), 0));
    }

    private function move(Subscription $subscription, FeedMoveModel $move): void
    {
        $service = self::getContainer()->get(FeedTagMove::class);
        self::assertInstanceOf(FeedTagMove::class, $service);
        $service->move($subscription, $move);
    }

    private function tag(User $user, string $name): Tag
    {
        $tag = new Tag($user, $name);
        $this->entityManager->persist($tag);
        $this->entityManager->flush();

        return $tag;
    }

    /**
     * @param list<array{0: Tag, 1: int}> $tagPositions
     */
    private function taggedSubscription(User $user, string $url, array $tagPositions): Subscription
    {
        $subscription = new Subscription($user, $this->feed($url), $this->now());
        $this->entityManager->persist($subscription);
        foreach ($tagPositions as [$tag, $position]) {
            $subscription->addTag($tag, $position);
        }
        $this->entityManager->flush();

        return $subscription;
    }

    private function untaggedSubscription(User $user, string $url, int $position): Subscription
    {
        $subscription = new Subscription($user, $this->feed($url), $this->now());
        $subscription->setPosition($position);
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    private function feed(string $url): Feed
    {
        $feed = new Feed($url);
        $this->entityManager->persist($feed);

        return $feed;
    }

    /** @return list<string> */
    private function tagNames(Subscription $subscription): array
    {
        return array_values(array_map(
            static fn (Tag $tag): string => $tag->getName(),
            $subscription->getTags()->toArray(),
        ));
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-01-01T00:00:00Z');
    }
}
