<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\HidesShorts;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\StateMarks;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class EntryControllerMutedTest extends ApiTestCase
{
    use HidesShorts;
    use MutesEntries;
    use NamesLabels;

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private User $user;

    /** @var array<string, string> */
    private array $headers;

    private Feed $feed;

    private Tag $tag;

    private Subscription $subscription;

    private Rule $rule;

    private Entry $newestMuted;

    private Entry $starredMuted;

    private Entry $plain;

    private Entry $readMuted;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = $this->entityManager();
        $this->user = $this->factory()->create('muted-listing@example.com');
        $this->headers = $this->bearerFor($this->user);
        $this->feed = $this->persistFeed('https://muted-listing.example/feed.xml');
        $this->tag = new Tag($this->user, 'muted news');
        $this->entityManager->persist($this->tag);
        $this->subscription = $this->subscribeTagged($this->feed);
        $this->rule = $this->persistRule($this->user, RuleConditionKind::Words, '(g+)');

        $this->newestMuted = $this->persistDatedEntry($this->feed, 'A', '2026-11-29 04:00:00');
        $this->plain = $this->persistDatedEntry($this->feed, 'C', '2026-11-29 03:00:00');
        $this->starredMuted = $this->persistDatedEntry($this->feed, 'B', '2026-11-29 02:00:00');
        $this->readMuted = $this->persistDatedEntry($this->feed, 'E', '2026-11-29 01:00:00');
        foreach ([$this->newestMuted, $this->starredMuted, $this->readMuted] as $entry) {
            $this->muteEntry($this->user, $entry, $this->rule);
        }
        $this->entityManager->persist(StateMarks::markFavorite(new EntryState($this->user, $this->starredMuted)));
        $read = new EntryState($this->user, $this->readMuted);
        $read->hide(new \DateTimeImmutable('2026-11-29 05:00:00'));
        $this->entityManager->persist($read);
        $this->entityManager->flush();
    }

    public function testTheMutedListShowsWhatAllItemsHidesWithItsReason(): void
    {
        $page = $this->fetchList('muted=1');

        self::assertSame($this->collectEntryIds([$this->newestMuted, $this->readMuted]), self::collectIds($page));
        self::assertIsArray($page['entries']);
        self::assertIsArray($page['entries'][0]);
        self::assertSame(['kind' => 'words', 'term' => '(g+)'], $page['entries'][0]['mutedBy']);
    }

    public function testTheMutedListPagesWithACursor(): void
    {
        $first = $this->fetchList('muted=1&limit=1');
        self::assertIsString($first['nextCursor']);

        $second = $this->fetchList('muted=1&limit=1&cursor=' . rawurlencode($first['nextCursor']));

        self::assertSame($this->collectEntryIds([$this->newestMuted]), self::collectIds($first));
        self::assertSame($this->collectEntryIds([$this->readMuted]), self::collectIds($second));
    }

    public function testTheMutedListSkipsCollapse(): void
    {
        $otherFeed = $this->persistFeed('https://muted-listing-copies.example/feed.xml');
        $this->subscribeTagged($otherFeed);
        $copies = [
            $this->persistCopy($this->feed, '2026-11-29 07:00:00'),
            $this->persistCopy($otherFeed, '2026-11-29 06:00:00'),
        ];
        foreach ($copies as $copy) {
            $this->muteEntry($this->user, $copy, $this->rule);
        }

        $listed = self::collectIds($this->fetchList('muted=1'));

        self::assertSame($this->collectEntryIds($copies), \array_slice($listed, 0, 2));
    }

    public function testARuleNarrowsTheMutedListToWhatItHides(): void
    {
        $otherRule = $this->persistRule($this->user, RuleConditionKind::Words, 'other');
        $this->muteEntry($this->user, $this->plain, $otherRule);

        $page = $this->fetchList('muted=1&rule=' . $this->rule->requireId());

        self::assertSame($this->collectEntryIds([$this->newestMuted, $this->readMuted]), self::collectIds($page));
        self::assertSame(
            $this->collectEntryIds([$this->plain]),
            self::collectIds($this->fetchList('muted=1&rule=' . $otherRule->requireId())),
        );
    }

    public function testTheMutedListKeepsWhatAFeedOutOfAllItemsHides(): void
    {
        $this->subscription->changeInclusions(new InclusionChange(allItems: false));
        $this->entityManager->flush();

        self::assertSame([], self::collectIds($this->fetchList('view=all')));
        self::assertSame(
            $this->collectEntryIds([$this->newestMuted, $this->readMuted]),
            self::collectIds($this->fetchList('muted=1&rule=' . $this->rule->requireId())),
        );
    }

    public function testARuleListsAsManyEntriesAsSettingsSaysItHides(): void
    {
        $listed = self::collectIds($this->fetchList('muted=1&rule=' . $this->rule->requireId()));

        self::assertCount($this->fetchRuleMatchCount(), $listed);
    }

    public function testAShortOnlyThePreferenceHidesIsOnNoMutedListAndInNoRulesCount(): void
    {
        $short = $this->persistShort($this->feed, 'Short');
        $this->hideShorts($this->user);
        $muted = $this->collectEntryIds([$this->newestMuted, $this->readMuted]);

        self::assertNotContains($short->requireId(), self::collectIds($this->fetchList('view=all')));
        self::assertSame($muted, self::collectIds($this->fetchList('muted=1')));
        self::assertSame($muted, self::collectIds($this->fetchList('muted=1&rule=' . $this->rule->requireId())));
        self::assertSame(\count($muted), $this->fetchRuleMatchCount());
    }

    public function testAnotherUsersRuleIsNotFound(): void
    {
        $stranger = $this->factory()->create('muted-stranger@example.com');
        $strangersRule = $this->persistRule($stranger, RuleConditionKind::Words, '(g+)');

        $this->client->request(
            'GET',
            '/api/entries?muted=1&rule=' . $strangersRule->requireId(),
            server: $this->headers,
        );

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
    }

    public function testALabelRuleIsNotFoundOnTheMutedList(): void
    {
        $labelRule = $this->persistLabelingRule($this->labelNamed($this->user, 'Politics'));

        $this->client->request(
            'GET',
            '/api/entries?view=all&muted=1&rule=' . $labelRule->requireId(),
            server: $this->headers,
        );

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
    }

    public function testAMutedPageNamesTheRuleItIsNarrowedTo(): void
    {
        $narrowed = $this->fetchList('muted=1&rule=' . $this->rule->requireId());

        self::assertSame(['kind' => 'words', 'term' => '(g+)'], $narrowed['rule']);
        self::assertArrayNotHasKey('rule', $this->fetchList('muted=1'));
    }

    public function testAMutedPageNamesItsRuleEvenWithNoRow(): void
    {
        $quietRule = $this->persistRule($this->user, RuleConditionKind::Account, 'alice@example.social');

        $page = $this->fetchList('muted=1&rule=' . $quietRule->requireId());

        self::assertSame([], self::collectIds($page));
        self::assertSame(['kind' => 'account', 'term' => 'alice@example.social'], $page['rule']);
    }

    public function testAWrongScopeIsRefusedBeforeTheRuleIsLookedUp(): void
    {
        $this->client->request('GET', '/api/entries?muted=1&view=unread&rule=999999', server: $this->headers);

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testARuleWithoutTheMutedListIsRefused(): void
    {
        $this->client->request('GET', '/api/entries?rule=' . $this->rule->requireId(), server: $this->headers);

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('validation_error', $this->payload($this->client)['type']);
    }

    #[DataProvider('scopedLists')]
    public function testAListHidesItsMutesAndCountsNone(string $scope): void
    {
        $page = $this->fetchList($this->resolveScope($scope));

        self::assertArrayNotHasKey('mutedCount', $page);
        self::assertSame($this->collectEntryIds([$this->plain, $this->starredMuted]), self::collectIds($page));
    }

    /** @return iterable<string, array{string}> */
    public static function scopedLists(): iterable
    {
        yield 'all items' => ['view=all'];
        yield 'a tag' => ['tag={tag}'];
        yield 'a subscription' => ['subscription={subscription}'];
    }

    #[DataProvider('listsWithNoMutedList')]
    public function testMutedIsRefusedOffAllItems(string $scope): void
    {
        $this->client->request('GET', '/api/entries?muted=1&' . $this->resolveScope($scope), server: $this->headers);

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('validation_error', $this->payload($this->client)['type']);
    }

    /** @return iterable<string, array{string}> */
    public static function listsWithNoMutedList(): iterable
    {
        yield 'unread' => ['view=unread'];
        yield 'viewed' => ['view=viewed'];
        yield 'a tag' => ['tag={tag}'];
        yield 'a subscription' => ['subscription={subscription}'];
        yield 'a feed group' => ['group=feeds'];
        yield 'a network' => ['network=bluesky'];
        yield 'a label on the all view' => ['label=3'];
        yield 'a label on the kept view' => ['view=kept&label=unlabeled'];
        yield 'favorites' => ['view=favorites'];
        yield 'liked' => ['view=liked'];
        yield 'for you' => ['view=for-you'];
    }

    public function testADeepLinkOpensAMutedEntry(): void
    {
        $this->client->request('GET', '/api/entries/' . $this->newestMuted->requireId(), server: $this->headers);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testADeepLinkOpensAHiddenShort(): void
    {
        $short = $this->persistShort($this->feed, 'Short');
        $this->hideShorts($this->user);

        $this->client->request('GET', '/api/entries/' . $short->requireId(), server: $this->headers);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testAMutedRowOnTheMutedPageIsCompleted(): void
    {
        $this->client->request(
            'POST',
            '/api/entries/complete',
            server: $this->jsonBearerFor($this->user),
            content: json_encode(['ids' => [$this->newestMuted->requireId()]], \JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame($this->collectEntryIds([$this->newestMuted]), self::collectIds($this->payload($this->client)));
    }

    public function testAMutedFavoriteIsCompleted(): void
    {
        $this->client->request(
            'POST',
            '/api/entries/complete',
            server: $this->jsonBearerFor($this->user),
            content: json_encode(['ids' => [$this->starredMuted->requireId()]], \JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $completed = self::collectIds($this->payload($this->client));
        self::assertSame($this->collectEntryIds([$this->starredMuted]), $completed);
    }

    private function resolveScope(string $scope): string
    {
        return strtr($scope, [
            '{tag}' => (string) $this->tag->requireId(),
            '{subscription}' => (string) $this->subscription->requireId(),
        ]);
    }

    /** @return array<mixed> */
    private function fetchList(string $query): array
    {
        $this->client->request('GET', '/api/entries?' . $query, server: $this->headers);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $this->payload($this->client);
    }

    private function fetchRuleMatchCount(): int
    {
        $this->client->request('GET', '/api/me/rules', server: $this->headers);
        $rules = $this->payload($this->client)['rules'];
        self::assertIsArray($rules);
        self::assertIsArray($rules[0]);
        self::assertIsInt($rules[0]['matchCount']);

        return $rules[0]['matchCount'];
    }

    private function subscribeTagged(Feed $feed): Subscription
    {
        $subscription = new Subscription($this->user, $feed, new \DateTimeImmutable('2026-11-01 00:00:00'));
        $subscription->addTag($this->tag);
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    private function persistDatedEntry(Feed $feed, string $title, string $publishedAt): Entry
    {
        $published = new \DateTimeImmutable($publishedAt);
        $entry = new Entry($feed, uniqid('guid-', true), null, $title, $published, $published);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function persistCopy(Feed $feed, string $publishedAt): Entry
    {
        $published = new \DateTimeImmutable($publishedAt);
        $url = 'https://news.example/one-story';
        $entry = new Entry($feed, uniqid('copy-', true), $url, 'One story', $published, $published, 'urlhash-one');
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private function collectEntryIds(array $entries): array
    {
        return array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
    }

    /**
     * @param array<mixed> $page
     *
     * @return list<mixed>
     */
    private static function collectIds(array $page): array
    {
        self::assertIsArray($page['entries']);

        return array_values(array_map(static function (mixed $entry): mixed {
            self::assertIsArray($entry);

            return $entry['id'];
        }, $page['entries']));
    }
}
