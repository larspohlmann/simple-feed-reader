<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Subscription;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\TrendingFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Response;

final class TrendingStoryFollowControllerTest extends ApiTestCase
{
    private const string AUTHOR = 'https://bsky.app/profile/ann.example';

    private KernelBrowser $client;
    private TrendingFixtures $fixtures;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->clock = new MockClock('2031-05-14 10:00:00', 'UTC');
        self::getContainer()->set(NaiveUtcClock::class, new NaiveUtcClock($this->clock));
        $this->fixtures = new TrendingFixtures($this->entityManager());
    }

    public function testFollowingAStoryListsItWithNothingNew(): void
    {
        $reader = $this->signInAsOwner('follow-listed@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $alphaLeads = $this->fixtures->entry($alpha, 'Alpha leads', '2031-05-14 09:00:00');
        $betaFollows = $this->fixtures->entry($beta, 'Beta follows', '2031-05-14 08:00:00');
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $alphaLeads, $betaFollows);

        $this->follow($story);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([[
            'id' => $story->requireId(),
            'headline' => 'Alpha leads',
            'unreadEntryIds' => [$alphaLeads->requireId(), $betaFollows->requireId()],
            'newEntryIds' => [],
            'quiet' => false,
            'lastJoinedAt' => '2031-05-14T09:00:00+00:00',
            'includeInDigest' => false,
        ]], $this->followedStories());
    }

    public function testAReadArticleLeavesTheUnreadIdsAndAStoryReadThroughKeepsNone(): void
    {
        $reader = $this->signInAsOwner('follow-unread@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $read = $this->fixtures->entry($alpha, 'Read', '2031-05-14 09:00:00');
        $unread = $this->fixtures->entry($beta, 'Unread', '2031-05-14 08:00:00');
        $this->fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $read);
        $partlyRead = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 09:30:00', $read, $unread);
        $readThrough = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $read);
        $this->follow($partlyRead);
        $this->follow($readThrough);

        $this->client->request(
            'PATCH',
            \sprintf('/api/entries/%d/state', $read->requireId()),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"isViewed":true}',
        );

        self::assertResponseIsSuccessful();
        self::assertSame(
            [[$unread->requireId()], []],
            array_column($this->followedStories(), 'unreadEntryIds'),
        );
    }

    public function testFollowingTwiceKeepsTheFirstVisit(): void
    {
        $reader = $this->signInAsOwner('follow-twice@example.com');
        [$alpha, $beta, $gamma, $delta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);
        $this->fixtures->join(
            $story,
            '2031-05-14 11:00:00',
            $this->fixtures->entry($gamma, 'Gamma joins', '2031-05-14 11:00:00'),
            $this->fixtures->entry($delta, 'Delta joins', '2031-05-14 11:00:00'),
        );
        $this->clock->modify('2031-05-14 12:00:00');

        $this->follow($story);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([2], $this->newCounts());
    }

    public function testFollowingAnUnknownStoryIsNotFound(): void
    {
        $reader = $this->signInAsOwner('follow-unknown@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);

        $this->client->request('PUT', \sprintf('/api/trending/stories/%d/follow', $story->requireId() + 1));

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame('trending_story_not_found', $this->payload($this->client)['type']);
        self::assertSame([], $this->followedStories());
    }

    public function testFollowingAnotherUsersStoryIs404(): void
    {
        $reader = $this->signInAsOwner('follow-cross-user@example.com');
        $owner = $this->factory()->create('follow-cross-user-owner@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $this->fixtures->subscribe($owner, $alpha, $beta);
        $othersStory = $this->fixtures->storyOf(
            $owner,
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $this->fixtures->entry($alpha, 'First', '2031-05-14 09:00:00'),
            $this->fixtures->entry($beta, 'Second', '2031-05-14 09:00:00'),
        );

        $this->follow($othersStory);
        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame('trending_story_not_found', $this->payload($this->client)['type']);

        $this->client->request(
            'POST',
            '/api/trending/hidden',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['storyId' => $othersStory->requireId()], \JSON_THROW_ON_ERROR),
        );
        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame('trending_story_not_found', $this->payload($this->client)['type']);

        $this->open($othersStory);
        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame('trending_story_not_followed', $this->payload($this->client)['type']);

        self::assertSame(0, $this->rowsIn('trending_story_follow'));
        self::assertSame(0, $this->rowsIn('trending_story_hide'));
    }

    public function testUnfollowingRemovesTheRowAndIsIdempotent(): void
    {
        $reader = $this->signInAsOwner('follow-unfollow@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $kept = $this->storyOf($alpha, $beta);
        $this->follow($story);
        $this->follow($kept);

        $this->unfollow($story);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->unfollow($story);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        self::assertSame([$kept->requireId()], $this->followedStoryIds());
    }

    public function testMembersJoinedAfterTheVisitCountAsNew(): void
    {
        $reader = $this->signInAsOwner('follow-new@example.com');
        [$alpha, $beta, $gamma, $delta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);
        $this->fixtures->join(
            $story,
            '2031-05-14 10:00:00',
            $this->fixtures->entry($alpha, 'Joined as the reader looked', '2031-05-14 10:00:00'),
        );

        $this->fixtures->join(
            $story,
            '2031-05-14 11:00:00',
            $this->fixtures->entry($gamma, 'Gamma joins', '2031-05-14 11:00:00'),
            $this->fixtures->entry($delta, 'Delta joins', '2031-05-14 11:00:00'),
        );

        self::assertSame([2], $this->newCounts());
    }

    public function testOnlyUnreadMembersJoinedSinceTheVisitAreNew(): void
    {
        $reader = $this->signInAsOwner('follow-new-unread@example.com');
        [$alpha, $beta, $gamma] = $this->followedFeeds($reader);
        $unreadBefore = $this->fixtures->entry($alpha, 'Unread before', '2031-05-14 09:00:00');
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $unreadBefore);
        $this->follow($story);
        $readElsewhere = $this->fixtures->entry($beta, 'Beta joins', '2031-05-14 11:00:00');
        $unreadNew = $this->fixtures->entry($gamma, 'Gamma joins', '2031-05-14 11:00:00');
        $this->fixtures->join($story, '2031-05-14 11:00:00', $readElsewhere, $unreadNew);

        $this->markViewed($readElsewhere);

        $stories = $this->followedStories();
        self::assertSame(
            [[$unreadBefore->requireId(), $unreadNew->requireId()]],
            array_column($stories, 'unreadEntryIds'),
        );
        self::assertSame([[$unreadNew->requireId()]], array_column($stories, 'newEntryIds'));
    }

    public function testAnOldArticleGroupedInNowCountsAsNew(): void
    {
        $reader = $this->signInAsOwner('follow-old-article@example.com');
        [$alpha, $beta, $gamma] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);

        $this->fixtures->join(
            $story,
            '2031-05-14 11:00:00',
            $this->fixtures->entry($gamma, 'Published three days ago', '2031-05-11 10:00:00'),
        );

        self::assertSame([1], $this->newCounts());
    }

    public function testNewCountsRowsAsTheUnreadListFoldsThem(): void
    {
        $reader = $this->signInAsOwner('follow-once@example.com');
        [$alpha, $beta, , , $ann, $ben] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);

        $this->fixtures->join(
            $story,
            '2031-05-14 11:00:00',
            $this->fixtures->article($alpha, 'One article', '2031-05-14 11:00:00', 'https://news.example/one'),
            $this->fixtures->article($beta, 'One article', '2031-05-14 11:00:00', 'https://news.example/one'),
            $this->post($ann, 'First post', self::AUTHOR),
            $this->post($ben, 'Second post', self::AUTHOR),
        );

        self::assertSame([3], $this->newCounts());
    }

    public function testAFeedSwitchedOutOfTrendingAfterTheBuildStillCountsAsNew(): void
    {
        $reader = $this->signInAsOwner('follow-included@example.com');
        [$alpha, $beta, $gamma] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);
        $this->fixtures->join(
            $story,
            '2031-05-14 11:00:00',
            $this->fixtures->entry($beta, 'Switched out later', '2031-05-14 11:00:00'),
            $this->fixtures->entry($gamma, 'Included', '2031-05-14 11:00:00'),
        );

        $this->switchOutOfTrending($reader, $this->reloaded($beta));

        self::assertSame([2], $this->newCounts());
    }

    public function testOpeningClearsTheNewCount(): void
    {
        $reader = $this->signInAsOwner('follow-opened@example.com');
        [$alpha, $beta, $gamma, $delta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);
        $this->fixtures->join(
            $story,
            '2031-05-14 11:00:00',
            $this->fixtures->entry($gamma, 'Gamma joins', '2031-05-14 11:00:00'),
        );
        $this->clock->modify('2031-05-14 12:00:00');

        $this->open($story);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([0], $this->newCounts());
        $this->open($story);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->fixtures->join(
            $this->reloaded($story),
            '2031-05-14 12:00:01',
            $this->fixtures->entry($this->reloaded($delta), 'Delta joins', '2031-05-14 12:00:01'),
        );
        self::assertSame([1], $this->newCounts());
    }

    public function testOpeningAStoryNotFollowedIsNotFound(): void
    {
        $reader = $this->signInAsOwner('follow-open-unfollowed@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);

        $this->open($story);

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame('trending_story_not_followed', $this->payload($this->client)['type']);
        self::assertSame('Trending story not followed', $this->payload($this->client)['title']);
    }

    public function testAFollowedStoryJoinsAndLeavesTheDigest(): void
    {
        $reader = $this->signInAsOwner('follow-digest@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);

        $this->includeInDigest($story, true);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([true], $this->digestFlags());
        $this->includeInDigest($story, true);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->includeInDigest($story, false);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([false], $this->digestFlags());
    }

    public function testFollowingAgainKeepsTheStoryInTheDigest(): void
    {
        $reader = $this->signInAsOwner('follow-digest-again@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);
        $this->includeInDigest($story, true);

        $this->follow($story);

        self::assertSame([true], $this->digestFlags());
    }

    public function testChangingTheDigestOfAStoryNotFollowedIsNotFound(): void
    {
        $reader = $this->signInAsOwner('follow-digest-unfollowed@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);

        $this->includeInDigest($story, true);

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame('trending_story_not_followed', $this->payload($this->client)['type']);
    }

    public function testChangingTheDigestNeedsTheFlag(): void
    {
        $reader = $this->signInAsOwner('follow-digest-empty@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);

        $this->client->request(
            'PATCH',
            \sprintf('/api/trending/stories/%d/follow', $story->requireId()),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{}',
        );

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testAStoryWithNothingJoinedForTwoDaysIsQuiet(): void
    {
        $reader = $this->signInAsOwner('follow-quiet@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $quiet = $this->storyOf($alpha, $beta, '2031-05-14 09:00:00');
        $active = $this->storyOf($alpha, $beta, '2031-05-14 10:00:00');
        $this->clock->modify('2031-05-16 09:00:00');
        $this->follow($quiet);
        $this->follow($active);

        $stories = $this->followedStories();

        self::assertSame([$active->requireId(), $quiet->requireId()], array_column($stories, 'id'));
        self::assertSame([false, true], array_column($stories, 'quiet'));
    }

    public function testTheHeadlinePrefersTheNewestArticleOverANewerPost(): void
    {
        $reader = $this->signInAsOwner('follow-headline@example.com');
        [$alpha, $beta, , , $ann] = $this->followedFeeds($reader);
        $story = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $this->fixtures->entry($alpha, 'Older article', '2031-05-14 07:00:00'),
            $this->fixtures->entry($beta, 'Newest article', '2031-05-14 08:00:00'),
            $this->post($ann, 'A newer post', null),
        );

        $this->follow($story);

        self::assertSame(['Newest article'], array_column($this->followedStories(), 'headline'));
    }

    public function testEachStoryIsHeadedByItsOwnMembers(): void
    {
        $reader = $this->signInAsOwner('follow-headline-own@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $older = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 08:00:00',
            $this->fixtures->entry($alpha, 'Older story', '2031-05-14 08:00:00'),
        );
        $newer = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $this->fixtures->entry($beta, 'Newer story', '2031-05-14 09:00:00'),
        );
        $this->follow($older);
        $this->follow($newer);

        self::assertSame(['Newer story', 'Older story'], array_column($this->followedStories(), 'headline'));
    }

    public function testAStoryOfPostsAloneIsHeadedByItsNewestPost(): void
    {
        $reader = $this->signInAsOwner('follow-headline-posts@example.com');
        [, , , , $ann, $ben] = $this->followedFeeds($reader);
        $story = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $this->fixtures->entry($ann, 'Older post', '2031-05-14 07:00:00'),
            $this->fixtures->entry($ben, 'Newer post', '2031-05-14 08:00:00'),
        );

        $this->follow($story);

        self::assertSame(['Newer post'], array_column($this->followedStories(), 'headline'));
    }

    public function testAFeedUnsubscribedFromNeitherCountsAsNewNorHeadsAFollowedStory(): void
    {
        $reader = $this->signInAsOwner('follow-unsubscribed@example.com');
        [$alpha, $beta, $gamma] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);
        $this->fixtures->join(
            $story,
            '2031-05-14 11:00:00',
            $this->fixtures->entry($gamma, 'Gamma joins', '2031-05-14 11:00:00'),
        );

        $this->entityManager()->getConnection()->executeStatement(
            'DELETE FROM subscription WHERE user_id = ? AND feed_id = ?',
            [$reader->requireId(), $gamma->requireId()],
        );

        $stories = $this->followedStories();
        self::assertSame([$story->requireId()], array_column($stories, 'id'));
        self::assertSame(['Second'], array_column($stories, 'headline'));
        self::assertSame([[]], array_column($stories, 'newEntryIds'));
    }

    public function testAFollowedStoryWithNoSubscribedFeedLeftStaysListedWithoutAHeadline(): void
    {
        $reader = $this->signInAsOwner('follow-none-subscribed@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);

        $this->entityManager()->getConnection()
            ->executeStatement('DELETE FROM subscription WHERE user_id = ?', [$reader->requireId()]);

        $stories = $this->followedStories();
        self::assertSame([$story->requireId()], array_column($stories, 'id'));
        self::assertSame([null], array_column($stories, 'headline'));
        self::assertSame([[]], array_column($stories, 'newEntryIds'));
    }

    public function testOtherReadersFollowsAreTheirOwn(): void
    {
        $reader = $this->signInAsOwner('follow-own@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $other = $this->factory()->create('follow-own-other@example.com');
        $this->fixtures->subscribe($other, $alpha, $beta);
        $story = $this->storyOf($alpha, $beta);
        $this->follow($story);

        $this->authenticate($this->client, $other);
        self::assertSame([], $this->followedStories());
        $this->open($story);
        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        $this->follow($story);
        $this->unfollow($story);

        $this->authenticate($this->client, $reader);
        self::assertSame([$story->requireId()], $this->followedStoryIds());
    }

    public function testFollowedStoriesAreNewestJoinedFirst(): void
    {
        $reader = $this->signInAsOwner('follow-order@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $oldest = $this->storyOf($alpha, $beta, '2031-05-14 08:00:00');
        $newer = $this->storyOf($alpha, $beta, '2031-05-14 09:00:00');
        $newest = $this->storyOf($alpha, $beta, '2031-05-14 09:00:00');
        $this->follow($newer);
        $this->follow($oldest);
        $this->follow($newest);

        self::assertSame(
            [$newest->requireId(), $newer->requireId(), $oldest->requireId()],
            $this->followedStoryIds(),
        );
    }

    #[DataProvider('routes')]
    public function testRejectsAnonymous(string $method, string $path): void
    {
        $this->client->request($method, $path);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /** @return iterable<string, array{string, string}> */
    public static function routes(): iterable
    {
        yield 'follow' => ['PUT', '/api/trending/stories/1/follow'];
        yield 'unfollow' => ['DELETE', '/api/trending/stories/1/follow'];
        yield 'digest' => ['PATCH', '/api/trending/stories/1/follow'];
        yield 'opened' => ['POST', '/api/trending/stories/1/opened'];
        yield 'followed' => ['GET', '/api/trending/followed'];
    }

    private function signInAsOwner(string $email): User
    {
        $reader = $this->signIn($this->client, $email);
        $this->fixtures = $this->fixtures->ownedBy($reader);

        return $reader;
    }

    private function rowsIn(string $table): int
    {
        $count = $this->entityManager()->getConnection()->fetchOne(\sprintf('SELECT COUNT(*) FROM %s', $table));
        self::assertIsNumeric($count);

        return (int) $count;
    }

    /** @return array{Feed, Feed, Feed, Feed, Feed, Feed} four article feeds and two social accounts the reader follows */
    private function followedFeeds(User $reader): array
    {
        $feeds = [
            $this->fixtures->feed('alpha'),
            $this->fixtures->feed('beta'),
            $this->fixtures->feed('gamma'),
            $this->fixtures->feed('delta'),
            $this->fixtures->feed('ann', SocialNetwork::Bluesky),
            $this->fixtures->feed('ben', SocialNetwork::Bluesky),
        ];
        $this->fixtures->subscribe($reader, ...$feeds);

        return $feeds;
    }

    private function storyOf(Feed $first, Feed $second, string $joinedAt = '2031-05-14 09:00:00'): TrendingStory
    {
        return $this->fixtures->story(
            TrendingWindow::Day,
            $joinedAt,
            $this->fixtures->entry($first, 'First', $joinedAt),
            $this->fixtures->entry($second, 'Second', $joinedAt),
        );
    }

    private function post(Feed $feed, string $title, ?string $authorUrl): Entry
    {
        $post = $this->fixtures->entry($feed, $title, '2031-05-14 10:30:00');
        $post->setAuthor(new EntryAuthor('Ann', $authorUrl));

        return $post;
    }

    /**
     * Requests after the first reset the entity manager, which forgets what the test built before them.
     *
     * @template T of TrendingStory|Feed
     *
     * @param T $entity
     *
     * @return T
     */
    private function reloaded(TrendingStory|Feed $entity): TrendingStory|Feed
    {
        $reloaded = $this->entityManager()->find($entity::class, $entity->requireId());
        self::assertInstanceOf($entity::class, $reloaded);

        return $reloaded;
    }

    private function switchOutOfTrending(User $user, Feed $feed): void
    {
        $subscription = $this->entityManager()->getRepository(Subscription::class)
            ->findOneBy(['user' => $user, 'feed' => $feed]);
        self::assertInstanceOf(Subscription::class, $subscription);
        $subscription->changeInclusions(new InclusionChange(trending: false));
        $this->entityManager()->flush();
    }

    private function follow(TrendingStory $story): void
    {
        $this->client->request('PUT', \sprintf('/api/trending/stories/%d/follow', $story->requireId()));
    }

    private function includeInDigest(TrendingStory $story, bool $includeInDigest): void
    {
        $this->client->request(
            'PATCH',
            \sprintf('/api/trending/stories/%d/follow', $story->requireId()),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['includeInDigest' => $includeInDigest], \JSON_THROW_ON_ERROR),
        );
    }

    /** @return list<mixed> */
    private function digestFlags(): array
    {
        return array_column($this->followedStories(), 'includeInDigest');
    }

    private function markViewed(Entry $entry): void
    {
        $this->client->request(
            'PATCH',
            \sprintf('/api/entries/%d/state', $entry->requireId()),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"isViewed":true}',
        );
        self::assertResponseIsSuccessful();
    }

    private function unfollow(TrendingStory $story): void
    {
        $this->client->request('DELETE', \sprintf('/api/trending/stories/%d/follow', $story->requireId()));
    }

    private function open(TrendingStory $story): void
    {
        $this->client->request('POST', \sprintf('/api/trending/stories/%d/opened', $story->requireId()));
    }

    /** @return list<array<string, mixed>> */
    private function followedStories(): array
    {
        $this->client->request('GET', '/api/trending/followed');
        self::assertResponseIsSuccessful();
        $stories = $this->payload($this->client)['stories'];
        self::assertIsArray($stories);

        return array_values(array_map(static function (mixed $story): array {
            self::assertIsArray($story);

            /** @var array<string, mixed> $story */
            return $story;
        }, $stories));
    }

    /** @return list<mixed> */
    private function followedStoryIds(): array
    {
        return array_column($this->followedStories(), 'id');
    }

    /** @return list<int> */
    private function newCounts(): array
    {
        return array_map(
            static fn (mixed $newEntryIds): int => \is_array($newEntryIds) ? \count($newEntryIds) : -1,
            array_column($this->followedStories(), 'newEntryIds'),
        );
    }
}
