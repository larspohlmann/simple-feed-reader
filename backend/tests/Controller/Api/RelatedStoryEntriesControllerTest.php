<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Feed;
use App\Entity\User;
use App\Enum\TrendingWindow;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\StoredUserSettings;
use App\Tests\Support\TrendingFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Response;

final class RelatedStoryEntriesControllerTest extends ApiTestCase
{
    private const string LINK = 'https://news.example/a';

    private KernelBrowser $client;
    private TrendingFixtures $fixtures;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::getContainer()->set(
            NaiveUtcClock::class,
            new NaiveUtcClock(new MockClock('2031-05-14 10:00:00', 'UTC')),
        );
        $this->fixtures = new TrendingFixtures($this->entityManager());
    }

    public function testItListsTheOtherArticlesOfTheEntrysStoriesNewestFirst(): void
    {
        $reader = $this->signInAsOwner('related-list@example.com');
        [$alpha, $beta, $gamma] = $this->followedFeeds($reader);
        $entry = $this->fixtures->entry($alpha, 'Asked about', '2031-05-14 07:00:00');
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $entry,
            $this->fixtures->entry($beta, 'Older', '2031-05-14 08:00:00'),
            $this->fixtures->entry($gamma, 'Newer', '2031-05-14 09:00:00'),
        );

        $page = $this->related($entry->requireId());

        self::assertSame(['Newer', 'Older'], $this->titles($page));
        self::assertSame(2, $page['memberCount']);
    }

    public function testItNamesTheStoryAndWhetherTheReaderFollowsIt(): void
    {
        $reader = $this->signInAsOwner('related-story@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $entry = $this->fixtures->entry($alpha, 'Asked about', '2031-05-14 07:00:00');
        $story = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $entry,
            $this->fixtures->entry($beta, 'Other', '2031-05-14 08:00:00'),
        );

        $page = $this->related($entry->requireId());
        self::assertSame(['id' => $story->requireId(), 'followed' => false], $page['story']);

        $this->fixtures->follow($reader, $story, '2031-05-14 09:30:00');
        $page = $this->related($entry->requireId());
        self::assertSame(['id' => $story->requireId(), 'followed' => true], $page['story']);
    }

    public function testAHiddenStoryStillCounts(): void
    {
        $reader = $this->signInAsOwner('related-hidden@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $entry = $this->fixtures->entry($alpha, 'Asked about', '2031-05-14 07:00:00');
        $story = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $entry,
            $this->fixtures->entry($beta, 'Other', '2031-05-14 08:00:00'),
        );
        $this->fixtures->hide($reader, $story);

        $page = $this->related($entry->requireId());

        self::assertSame(['Other'], $this->titles($page));
        self::assertSame(1, $page['memberCount']);
    }

    public function testItListsTheStoriesOfALink(): void
    {
        $reader = $this->signInAsOwner('related-link@example.com');
        [$alpha, $beta] = $this->followedFeeds($reader);
        $story = $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $this->fixtures->postSharing($alpha, 'Sharing post', '2031-05-14 07:00:00', self::LINK),
            $this->fixtures->entry($beta, 'Other member', '2031-05-14 08:00:00'),
        );

        $page = $this->relatedLink(self::LINK);

        self::assertSame(['Other member'], $this->titles($page));
        self::assertSame(1, $page['memberCount']);
        self::assertSame(['id' => $story->requireId(), 'followed' => false], $page['story']);
    }

    public function testItPagesWithTheUsualCursor(): void
    {
        $reader = $this->signInAsOwner('related-pages@example.com');
        [$alpha, $beta, $gamma] = $this->followedFeeds($reader);
        $entry = $this->fixtures->entry($alpha, 'Asked about', '2031-05-14 06:00:00');
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $entry,
            $this->fixtures->entry($beta, 'Oldest', '2031-05-14 07:00:00'),
            $this->fixtures->entry($gamma, 'Newest', '2031-05-14 09:00:00'),
            $this->fixtures->entry($beta, 'Middle', '2031-05-14 08:00:00'),
        );

        $first = $this->related($entry->requireId(), ['limit' => 2]);
        self::assertSame(['Newest', 'Middle'], $this->titles($first));
        self::assertIsString($first['nextCursor']);
        self::assertSame(3, $first['memberCount']);

        $second = $this->related($entry->requireId(), ['limit' => 2, 'cursor' => $first['nextCursor']]);
        self::assertSame(['Oldest'], $this->titles($second));
        self::assertNull($second['nextCursor']);
        self::assertSame(3, $second['memberCount']);
    }

    public function testAReaderWithTrendingOffGetsAnEmptyPage(): void
    {
        $reader = $this->signInAsOwner('related-trending-off@example.com');
        [$alpha, $beta, $gamma] = $this->followedFeeds($reader);
        $entry = $this->fixtures->entry($alpha, 'Asked about', '2031-05-14 07:00:00');
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $entry,
            $this->fixtures->postSharing($beta, 'Sharing post', '2031-05-14 07:30:00', self::LINK),
            $this->fixtures->entry($gamma, 'Other', '2031-05-14 08:00:00'),
        );
        StoredUserSettings::reading($this->entityManager(), $reader)->setTrendingEnabled(false);
        $this->entityManager()->flush();

        foreach ([$this->related($entry->requireId()), $this->relatedLink(self::LINK)] as $page) {
            self::assertSame([], $page['entries']);
            self::assertNull($page['nextCursor']);
            self::assertSame(0, $page['memberCount']);
            self::assertNull($page['story']);
        }
    }

    public function testAnUnknownEntryAnswersAnEmptyPage(): void
    {
        $this->signInAsOwner('related-unknown@example.com');

        $page = $this->related(999_999);

        self::assertSame([], $page['entries']);
        self::assertNull($page['nextCursor']);
        self::assertSame(0, $page['memberCount']);
        self::assertNull($page['story']);
    }

    public function testAnUnparsableUrlAnswersAnEmptyPage(): void
    {
        $this->signInAsOwner('related-unparsable@example.com');

        $page = $this->relatedLink('not-a-url');

        self::assertSame([], $page['entries']);
        self::assertNull($page['nextCursor']);
        self::assertSame(0, $page['memberCount']);
    }

    public function testABlankUrlIsUnprocessable(): void
    {
        $this->signInAsOwner('related-blank@example.com');

        $this->postLink(['url' => '']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testTheLinkRouteDoesNotCollideWithAnEntryRoute(): void
    {
        $this->signInAsOwner('related-route@example.com');

        $this->postLink(['url' => self::LINK]);

        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('memberCount', $this->payload($this->client));
    }

    public function testALinkInTheRequestUrlIsRefused(): void
    {
        $this->signInAsOwner('related-get@example.com');

        $this->client->request('GET', '/api/entries/story-related', ['url' => self::LINK]);

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testALinksArticlesArePagedByTheBody(): void
    {
        $reader = $this->signInAsOwner('related-link-paging@example.com');
        [$alpha, $beta, $gamma] = $this->followedFeeds($reader);
        $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $this->fixtures->postSharing($alpha, 'Sharing post', '2031-05-14 07:00:00', self::LINK),
            $this->fixtures->entry($beta, 'Older', '2031-05-14 08:00:00'),
            $this->fixtures->entry($gamma, 'Newer', '2031-05-14 09:00:00'),
        );

        $first = $this->relatedLink(self::LINK, ['limit' => 1]);
        $second = $this->relatedLink(self::LINK, ['limit' => 1, 'cursor' => $first['nextCursor']]);

        self::assertSame(['Newer'], $this->titles($first));
        self::assertSame(['Older'], $this->titles($second));
    }

    public function testItRequiresAuthentication(): void
    {
        $this->client->request('GET', '/api/entries/1/story-related');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testALinksArticlesRequireAuthentication(): void
    {
        $this->postLink(['url' => self::LINK]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function signInAsOwner(string $email): User
    {
        $reader = $this->signIn($this->client, $email);
        $this->fixtures = $this->fixtures->ownedBy($reader);

        return $reader;
    }

    /** @return array{Feed, Feed, Feed} */
    private function followedFeeds(User $reader): array
    {
        $feeds = [$this->fixtures->feed('alpha'), $this->fixtures->feed('beta'), $this->fixtures->feed('gamma')];
        $this->fixtures->subscribe($reader, ...$feeds);

        return $feeds;
    }

    /**
     * @param array<string, int|string> $parameters
     *
     * @return array<string, mixed>
     */
    private function related(int $entryId, array $parameters = []): array
    {
        $this->client->request('GET', \sprintf('/api/entries/%d/story-related', $entryId), $parameters);
        self::assertResponseIsSuccessful();

        return $this->payload($this->client);
    }

    /**
     * @param array<string, mixed> $paging
     *
     * @return array<string, mixed>
     */
    private function relatedLink(string $url, array $paging = []): array
    {
        $this->postLink(['url' => $url, ...$paging]);
        self::assertResponseIsSuccessful();

        return $this->payload($this->client);
    }

    /** @param array<string, mixed> $body */
    private function postLink(array $body): void
    {
        $this->client->request(
            'POST',
            '/api/entries/story-related',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return list<mixed>
     */
    private function titles(array $page): array
    {
        $entries = $page['entries'];
        self::assertIsArray($entries);

        return array_column($entries, 'title');
    }
}
