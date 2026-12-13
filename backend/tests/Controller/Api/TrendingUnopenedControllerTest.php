<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\StoredUserSettings;
use App\Tests\Support\TrendingFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class TrendingUnopenedControllerTest extends ApiTestCase
{
    private const string ENDPOINT = '/api/trending/unopened';

    /** @return iterable<string, array{string}> */
    public static function sidebarEndpoints(): iterable
    {
        yield 'the counts poll' => ['/api/subscriptions/counts'];
        yield 'the sidebar list' => ['/api/subscriptions'];
    }

    public function testCountsTheUnopenedStoriesOfTheDayWhenNoWindowIsAsked(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('trending-counts-day@example.com');
        $this->seedStories($user);

        $client->request('GET', self::ENDPOINT, server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['window' => 'day', 'unopened' => 2], $this->payload($client));
    }

    public function testCountsTheUnopenedStoriesOfTheAskedWindow(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('trending-counts-week@example.com');
        $this->seedStories($user);

        $client->request('GET', self::ENDPOINT . '?window=week', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['window' => 'week', 'unopened' => 1], $this->payload($client));
    }

    public function testReportsNoUnopenedStoryWhenTheReaderSwitchedTrendingOff(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('trending-counts-off@example.com');
        $this->seedStories($user);
        $this->switchTrendingOff($user);

        $client->request('GET', self::ENDPOINT . '?window=week', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['window' => 'week', 'unopened' => 0], $this->payload($client));
    }

    public function testAStoryOnlyPostsCarryCountsUntilItsLeadIsOpened(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('trending-counts-card-led@example.com');
        $fixtures = (new TrendingFixtures($this->entityManager()))->ownedBy($user);
        $ann = $fixtures->feed('ann', SocialNetwork::Mastodon);
        $ben = $fixtures->feed('ben', SocialNetwork::Bluesky);
        $fixtures->subscribe($user, $ann, $ben);
        $lead = $fixtures->linkShare($ann, '2031-05-14 10:00:00', self::card('https://outlet.example/lighthouse'));
        $other = $fixtures->linkShare($ben, '2031-05-14 09:00:00', self::card('https://other.example/keepers'));
        $fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$lead, 'outlet.example'],
            [$other, 'other.example'],
        ]);

        $client->request('GET', self::ENDPOINT, server: $headers);
        self::assertSame(['window' => 'day', 'unopened' => 1], $this->payload($client));

        $this->markViewed($user, $lead);
        $client->request('GET', self::ENDPOINT, server: $headers);

        self::assertSame(['window' => 'day', 'unopened' => 0], $this->payload($client));
    }

    public function testAnUnknownWindowIsAValidationProblem(): void
    {
        $client = self::createClient();
        [$headers] = $this->bearerAndUser('trending-counts-unknown@example.com');

        $client->request('GET', self::ENDPOINT . '?window=month', server: $headers);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        $errors = $this->payload($client)['errors'] ?? null;
        self::assertIsArray($errors);
        self::assertArrayHasKey('window', $errors);
    }

    #[DataProvider('sidebarEndpoints')]
    public function testTheSidebarCountsLeaveTrendingOut(string $endpoint): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('trending-counts-apart@example.com');
        $this->seedStories($user);

        $client->request('GET', $endpoint . '?trendingWindow=month', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('trending', $this->payload($client));
    }

    private function switchTrendingOff(User $user): void
    {
        StoredUserSettings::reading($this->entityManager(), $user)->setTrendingEnabled(false);
        $this->entityManager()->flush();
    }

    private function seedStories(User $user): void
    {
        $fixtures = (new TrendingFixtures($this->entityManager()))->ownedBy($user);
        $feeds = array_map(
            static fn (string $name): Feed => $fixtures->feed($name),
            ['alpha', 'beta', 'gamma', 'delta', 'omega'],
        );
        $fixtures->subscribe($user, ...$feeds);

        $this->story($fixtures, TrendingWindow::Day, \array_slice($feeds, 0, 3));
        $this->story($fixtures, TrendingWindow::Day, \array_slice($feeds, 1, 3));
        $opened = $this->story($fixtures, TrendingWindow::Day, \array_slice($feeds, 2, 3));
        $this->story($fixtures, TrendingWindow::Day, \array_slice($feeds, 0, 1));
        $this->story($fixtures, TrendingWindow::Week, $feeds);
        $this->markViewed($user, $opened);
    }

    /**
     * @param list<Feed> $feeds
     *
     * @return Entry the story's first entry
     */
    private function story(TrendingFixtures $fixtures, TrendingWindow $window, array $feeds): Entry
    {
        $members = array_map(
            static fn (Feed $feed): Entry => $fixtures->entry($feed, 'Story', '2031-05-14 09:00:00'),
            $feeds,
        );
        $fixtures->story($window, '2031-05-14 10:00:00', ...$members);

        return $members[0];
    }

    private static function card(string $url): LinkCardContent
    {
        return new LinkCardContent($url, 'Lighthouse keepers strike', null, null, 'Outlet');
    }

    private function markViewed(User $user, Entry $entry): void
    {
        $state = new EntryState($user, $entry);
        $state->markViewed(new \DateTimeImmutable('2031-05-14 11:00:00'));
        $this->entityManager()->persist($state);
        $this->entityManager()->flush();
    }
}
