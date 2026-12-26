<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryMarks;
use App\Entity\InstanceSettingsUpdate;
use App\Entity\Label;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Enum\DebugAudience;
use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Enum\Theme;
use App\Enum\UserChangeKind;
use App\Http\EntryListPageJson;
use App\Repository\EntryQuery;
use App\Service\Library\SavedPosts\SavedFeeds;
use App\Service\Operations\Settings\InstanceSettings;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\HidesShorts;
use App\Tests\Support\LemmyPostCopies;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\RequestsRules;
use App\Tests\Support\RoutesSocialApis;
use App\Tests\Support\SavedPostFixtures;
use App\Tests\Support\SettingsRequests;
use App\Tests\Support\StubEarlyResponse;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

final class ListCacheWriteEffectsTest extends ApiTestCase
{
    use HidesShorts;
    use RequestsRules;
    use RoutesSocialApis;
    use SwitchesListCache;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        // social_writes counts in a FILESYSTEM pool that outlives the run, so a prior case's spend would trip a 429.
        self::bootKernel();
        $rateLimiterCache = self::getContainer()->get('test.cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();
        self::ensureKernelShutdown();
    }

    private const int MISSING_ENTRY_ID = 999999;

    private const string LEMMY_LIKE = 'POST https://lemmy.example/api/v3/post/like';

    private const string LEMMY_FIXTURES = __DIR__ . '/../../Fixtures/lemmy/';

    public function testMarkingAnEntryReadPatchesItsCopyOnAnotherView(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'copy-patch@example.com');
        $copies = LemmyPostCopies::persistPair($this->entityManager(), $reader);
        $this->showListSources();
        $this->fetchSubscriptionPage($client, $copies->all);

        $this->markReadBatch($client, [$copies->localCopy->requireId()]);

        $this->assertPatchedPageHidesTheCopy($client, $reader, $copies->all, $copies->allCopy);
    }

    public function testABatchWithAForeignEntryPatchesTheReadersOwnCopy(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'foreign-batch@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $foreignOwner = $this->factory()->create('foreign-owner@example.com');
        $foreignFeed = $fixtures->subscribe($foreignOwner, LemmyPostCopies::LOCAL_FEED)->getFeed();
        $ownSubscription = $fixtures->subscribe($reader, LemmyPostCopies::ALL_FEED);
        $foreign = LemmyPostCopies::persistCopy($this->entityManager(), $foreignFeed, 'foreign-copy');
        $ownCopy = LemmyPostCopies::persistCopy($this->entityManager(), $ownSubscription->getFeed(), 'own-copy');
        $this->showListSources();
        $this->fetchSubscriptionPage($client, $ownSubscription);

        $this->markReadBatch($client, [$foreign->requireId(), self::MISSING_ENTRY_ID]);

        $this->assertPatchedPageHidesTheCopy($client, $reader, $ownSubscription, $ownCopy);
    }

    public function testUnfavouritingASavedPostThatIsDiscardedRebuildsThePageWithoutIt(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'discarded-saved-post@example.com');
        $savedFeeds = self::getContainer()->get(SavedFeeds::class);
        self::assertInstanceOf(SavedFeeds::class, $savedFeeds);
        $subscription = $savedFeeds->ensureSubscription($reader, null);
        $saved = SavedPostFixtures::entry(
            $this->entityManager(),
            $subscription->getFeed(),
            'discarded-saved-post',
            'https://news.example.com/discarded',
        );
        $state = SavedPostFixtures::state($this->entityManager(), $reader, $saved);
        $state->replaceMarks(new EntryMarks(new \DateTimeImmutable('2026-07-01T00:00:00Z'), null, null));
        $this->entityManager()->flush();
        $this->showListSources();
        self::assertNotNull($this->findIsHidden($this->fetchSubscriptionPage($client, $subscription), $saved));

        $client->request(
            Request::METHOD_PATCH,
            '/api/entries/' . $saved->requireId() . '/state',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isFavorite' => false], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        $page = $this->fetchSubscriptionPage($client, $subscription);

        self::assertContains(UserChangeKind::ReaderWide, $this->collectRecordedKinds($reader->requireId()));
        self::assertSame('cache', $client->getResponse()->headers->get('X-List-Source'));
        self::assertNull($this->findIsHidden($page, $saved));
    }

    public function testYourStreamMarkReadServesTheUnreadPagePatched(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'your-stream-patch@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($reader, 'https://example.com/your-stream-patch.xml');
        $match = $fixtures->persistPost($subscription, 'stream-match', '2026-11-27T08:00:00Z');
        $other = $fixtures->persistPost($subscription, 'stream-other', '2026-11-27T07:00:00Z');
        $this->entityManager()->persist(
            new YourStreamEntry($reader, $match, new \DateTimeImmutable('2026-11-27 08:30:00'), 1.0, 'stem'),
        );
        $this->entityManager()->flush();
        $this->showListSources();
        $this->fetchUnreadPage($client);

        $this->sendJson($client, 'POST', '/api/entries/your-stream/mark-read', ['until' => '2026-11-27T09:00:00Z']);
        self::assertResponseIsSuccessful();
        $page = $this->fetchUnreadPage($client);

        self::assertSame('cache-patched', $client->getResponse()->headers->get('X-List-Source'));
        self::assertNull($this->findIsHidden($page, $match));
        self::assertFalse($this->findIsHidden($page, $other));
        self::assertSame(
            $this->pageJson()->buildPage(
                new EntryQuery($reader->requireId(), EntryView::Unread, limit: EntryQuery::MAX_LIMIT),
            )->json,
            $page,
        );
    }

    public function testLabelMarkReadServesTheUnreadPagePatched(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'label-mark-read-patch@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($reader, 'https://example.com/label-mark-read-patch.xml');
        $labelled = $fixtures->persistPost($subscription, 'with-label', '2026-11-27T08:00:00Z');
        $other = $fixtures->persistPost($subscription, 'without-label', '2026-11-27T07:00:00Z');
        $this->labelEntry($client, $labelled, $reader);
        $this->showListSources();
        $this->fetchUnreadPage($client);

        $this->sendJson($client, 'POST', '/api/entries/labeled/mark-read', ['until' => '2026-11-27T09:00:00Z']);
        self::assertResponseIsSuccessful();
        $page = $this->fetchUnreadPage($client);

        self::assertSame('cache-patched', $client->getResponse()->headers->get('X-List-Source'));
        self::assertNull($this->findIsHidden($page, $labelled));
        self::assertFalse($this->findIsHidden($page, $other));
    }

    public function testALabelAttachLeavesTheContentTokenUnset(): void
    {
        $client = self::createClient();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $reader = $this->signIn($client, 'label-attach-token@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($reader, 'https://example.com/label-attach-token.xml');
        $entry = $fixtures->persistPost($subscription, 'label-attach-token', '2026-11-27T08:00:00Z');
        $label = new Label($reader, 'attached');
        $this->entityManager()->persist($label);
        $this->entityManager()->flush();
        $this->forgetContentChanges();

        $client->request('PUT', '/api/entries/' . $entry->requireId() . '/labels/' . $label->requireId());

        self::assertResponseIsSuccessful();
        self::assertNull($this->marks()->findUnseenContentToken());
    }

    public function testAnUpvoteLeavesTheContentTokenUnset(): void
    {
        $client = $this->clientRouting(['lemmy.example'], [
            self::LEMMY_LIKE => new MockResponse((string) file_get_contents(self::LEMMY_FIXTURES . 'post-like.json')),
        ]);
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $reader = $this->signIn($client, 'upvote-token@example.com');
        $this->lemmyAccountOf($reader);
        $entryId = $this->persistLemmyPost($reader);
        $this->forgetContentChanges();

        $client->jsonRequest('PUT', '/api/entries/' . $entryId . '/vote', ['score' => 1]);

        self::assertResponseIsSuccessful();
        self::assertSame([self::LEMMY_LIKE], $this->routesAsked());
        self::assertNull($this->marks()->findUnseenContentToken());
    }

    public function testHidingShortsDropsTheReadersCachedPages(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'hide-shorts-pages@example.com');
        $short = $this->subscribeWithShort($reader, 'hide-shorts-pages');
        $this->showListSources();
        self::assertFalse($this->findIsHidden($this->fetchUnreadPage($client), $short));

        $this->changePreferences($client, ['hiddenTraits' => ['youtube_short' => true]]);
        $page = $this->fetchUnreadPage($client);

        self::assertNull($this->findIsHidden($page, $short));
        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($reader->requireId()));
    }

    public function testHidingShortsLeavesTheContentTokenUnset(): void
    {
        $client = self::createClient();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $reader = $this->signIn($client, 'hide-shorts-token@example.com');
        $this->subscribeWithShort($reader, 'hide-shorts-token');
        $this->forgetContentChanges();

        $this->changePreferences($client, ['hiddenTraits' => ['youtube_short' => true]]);

        self::assertNull($this->marks()->findUnseenContentToken());
    }

    public function testAfterAThemeChangeTheListIsServedFromTheCache(): void
    {
        $this->assertPreferencesLeaveTheListCached(['theme' => Theme::Classic->value]);
    }

    public function testRepeatingTheStoredChoiceIsServedFromTheCache(): void
    {
        $this->assertPreferencesLeaveTheListCached(['hiddenTraits' => ['youtube_short' => false]]);
    }

    public function testAfterAnAdminSettingsSaveTheListIsServedFromTheCache(): void
    {
        $client = self::createClient();
        $admin = $this->admin();
        $this->authenticate($client, $admin);
        $this->subscribeWithPost($admin, 'admin-settings');
        $this->showListSources();
        $this->fetchUnreadPage($client);

        $this->sendJson($client, 'PUT', '/api/admin/settings', (array) SettingsRequests::instance(
            listCacheStore: ListCacheStore::Filesystem->value,
            debugInformation: DebugAudience::Everyone->value,
        ));
        self::assertResponseIsSuccessful();
        $this->fetchUnreadPage($client);

        self::assertSame('cache', $client->getResponse()->headers->get('X-List-Source'));
    }

    public function testAfterNotificationsSeenTheListIsServedFromTheCache(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'notifications-seen-source@example.com');
        $this->subscribeWithPost($reader, 'notifications-seen');
        $this->showListSources();
        $this->fetchUnreadPage($client);

        $this->sendJson($client, 'POST', '/api/me/notifications/seen', ['network' => 'lemmy', 'upTo' => 1]);
        self::assertResponseIsSuccessful();
        $this->fetchUnreadPage($client);

        self::assertSame('cache', $client->getResponse()->headers->get('X-List-Source'));
    }

    public function testAfterLabellingAnUnmutedEntryTheListIsServedFromTheCache(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'label-unmuted-source@example.com');
        $entry = $this->subscribeWithPost($reader, 'label-unmuted');
        $this->showListSources();
        $this->fetchUnreadPage($client);

        $this->labelEntry($client, $entry, $reader);
        self::assertResponseIsSuccessful();
        $this->fetchUnreadPage($client);

        self::assertSame('cache', $client->getResponse()->headers->get('X-List-Source'));
    }

    public function testAfterAMarkUnreadEveryListIsServedFromTheCache(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'mark-unread-source@example.com');
        $entry = $this->subscribeWithPost($reader, 'mark-unread');
        $this->showListSources();
        $this->sendJson($client, 'PATCH', '/api/entries/' . $entry->requireId() . '/state', ['isHidden' => true]);
        self::assertResponseIsSuccessful();
        $this->fetchUnreadPage($client);
        $this->fetchAllPage($client);

        $this->sendJson($client, 'PATCH', '/api/entries/' . $entry->requireId() . '/state', ['isHidden' => false]);
        self::assertResponseIsSuccessful();
        $unread = $this->fetchUnreadPage($client);
        $unreadSource = $client->getResponse()->headers->get('X-List-Source');
        $this->fetchAllPage($client);

        self::assertSame('cache', $unreadSource);
        self::assertSame('cache-patched', $client->getResponse()->headers->get('X-List-Source'));
        self::assertFalse($this->findIsHidden($unread, $entry));
    }

    public function testWithoutAnEarlyResponseAReaderWideWriteMissesOnTheNextRead(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $reader = $this->signIn($client, 'no-early-response@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($reader, 'https://example.com/no-early-response.xml');
        $fixtures->persistPost($subscription, 'no-early-response', '2026-11-27T08:00:00Z');
        $this->showListSources();
        $this->fetchUnreadPage($client);
        $this->earlyResponse()->allowsWorkAfterResponse = false;
        $this->marks()->takeDirtyUsers();
        $buildsBeforeTheWrite = $this->countingBuilds()->builds;

        $this->renameSubscription($client, $subscription);
        self::assertResponseIsSuccessful();
        $buildsDuringTheWrite = $this->countingBuilds()->builds - $buildsBeforeTheWrite;
        $dirtyUsers = $this->marks()->takeDirtyUsers();
        $page = $this->fetchUnreadPage($client);

        self::assertSame(0, $buildsDuringTheWrite);
        self::assertSame([$reader->requireId()], $dirtyUsers);
        self::assertSame('database-cached', $client->getResponse()->headers->get('X-List-Source'));
        self::assertStringContainsString('Renamed', $page);
    }

    public function testOffStillRecordsAndRebuildsNothingAfterTheResponse(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $reader = $this->signIn($client, 'off-after-response@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($reader, 'https://example.com/off-after-response.xml');
        $fixtures->persistPost($subscription, 'off-after-response', '2026-11-27T08:00:00Z');
        $this->showListSources();
        $this->fetchUnreadPage($client);
        self::assertNotSame([], $this->opens()->findOpenedViewKeys($reader->requireId()));
        self::storeListCacheStore(ListCacheStore::Off);
        $buildsBeforeTheWrite = $this->countingBuilds()->builds;

        $this->renameSubscription($client, $subscription);

        self::assertResponseIsSuccessful();
        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($reader->requireId()));
        self::assertSame($buildsBeforeTheWrite, $this->countingBuilds()->builds);
    }

    /**
     * @return iterable<string, array{\Closure(self, KernelBrowser, Entry, Subscription): void, list<UserChangeKind>}>
     */
    public static function declaredEffects(): iterable
    {
        yield 'None: notifications seen' => [
            static function (self $test, KernelBrowser $client): void {
                $test->sendJson($client, 'POST', '/api/me/notifications/seen', ['network' => 'lemmy', 'upTo' => 1]);
            },
            [],
        ];
        yield 'ReadState: batch mark-read' => [
            static function (self $test, KernelBrowser $client, Entry $entry): void {
                $test->sendJson($client, 'POST', '/api/entries/mark-read-batch', ['ids' => [$entry->requireId()]]);
            },
            [UserChangeKind::EntryState],
        ];
        yield 'RecordedByService: labelling a muted entry' => [
            static function (self $test, KernelBrowser $client, Entry $entry, Subscription $subscription): void {
                $test->labelEntry($client, $entry, $subscription->getUser());
            },
            [UserChangeKind::ReaderWide],
        ];
        yield 'ReaderWide: subscription rename' => [
            static function (self $test, KernelBrowser $client, Entry $entry, Subscription $subscription): void {
                $url = '/api/subscriptions/' . $subscription->requireId();
                $test->sendJson($client, 'PATCH', $url, ['customTitle' => 'Renamed']);
            },
            [UserChangeKind::ReaderWide],
        ];
        yield 'ReaderWide: a new rule' => [
            static function (self $test, KernelBrowser $client): void {
                $test->sendJson($client, 'POST', self::RULES, self::buildBody('words', 'climate'));
            },
            [UserChangeKind::ReaderWide],
        ];
        yield 'ReaderWide: a changed rule' => [
            static function (self $test, KernelBrowser $client): void {
                $test->sendJson($client, 'PUT', $test->findRuleUri(), self::buildBody('words', 'climate'));
            },
            [UserChangeKind::ReaderWide],
        ];
        yield 'ReaderWide: a deleted rule' => [
            static function (self $test, KernelBrowser $client): void {
                $client->request('DELETE', $test->findRuleUri());
            },
            [UserChangeKind::ReaderWide],
        ];
    }

    /**
     * @param \Closure(self, KernelBrowser, Entry, Subscription): void $write
     * @param list<UserChangeKind> $expectedKinds
     */
    #[DataProvider('declaredEffects')]
    public function testEachEffectCaseRecordsWhatItDeclares(\Closure $write, array $expectedKinds): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'declared-effect@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($reader, 'https://example.com/declared-effect.xml');
        $entry = $fixtures->persistPost($subscription, 'declared-effect', '2026-11-27T08:00:00Z');
        $this->muteForReader($reader, $entry);

        $write($this, $client, $entry, $subscription);

        self::assertResponseIsSuccessful();
        self::assertSame($expectedKinds, $this->collectRecordedKinds($reader->requireId()));
    }

    private function subscribeWithPost(User $reader, string $slug): Entry
    {
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($reader, 'https://example.com/' . $slug . '.xml');

        return $fixtures->persistPost($subscription, $slug, '2026-11-27T08:00:00Z');
    }

    private function subscribeWithShort(User $reader, string $slug): Entry
    {
        $short = $this->subscribeWithPost($reader, $slug);
        $this->entityManager = $this->entityManager();
        $this->recordAsShort($short);
        $this->entityManager->flush();

        return $short;
    }

    /** @param array<string, mixed> $preferences */
    private function changePreferences(KernelBrowser $client, array $preferences): void
    {
        $this->sendJson($client, 'PATCH', '/api/me/preferences', $preferences);
        self::assertResponseIsSuccessful();
    }

    /** @param array<string, mixed> $preferences */
    private function assertPreferencesLeaveTheListCached(array $preferences): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $reader = $this->signIn($client, 'cached-after-preferences@example.com');
        $this->subscribeWithShort($reader, 'cached-after-preferences');
        $this->showListSources();
        $this->fetchUnreadPage($client);
        $buildsBeforeTheWrite = $this->countingBuilds()->builds;

        $this->changePreferences($client, $preferences);
        self::assertNull($this->marks()->findUnseenContentToken());
        $this->fetchUnreadPage($client);

        self::assertSame($buildsBeforeTheWrite, $this->countingBuilds()->builds);
        self::assertSame('cache', $client->getResponse()->headers->get('X-List-Source'));
    }

    private function renameSubscription(KernelBrowser $client, Subscription $subscription): void
    {
        $this->sendJson($client, 'PATCH', '/api/subscriptions/' . $subscription->requireId(), [
            'customTitle' => 'Renamed',
        ]);
    }

    private function earlyResponse(): StubEarlyResponse
    {
        $earlyResponse = self::getContainer()->get(StubEarlyResponse::class);
        self::assertInstanceOf(StubEarlyResponse::class, $earlyResponse);

        return $earlyResponse;
    }

    private function fetchAllPage(KernelBrowser $client): string
    {
        $client->request('GET', '/api/entries?view=all&limit=100');
        self::assertResponseIsSuccessful();

        return (string) $client->getResponse()->getContent();
    }

    private function findRuleUri(): string
    {
        $rule = $this->entityManager()->getRepository(Rule::class)->findOneBy([]);
        self::assertInstanceOf(Rule::class, $rule);

        return self::buildRuleUri($rule->requireId());
    }

    private function muteForReader(User $reader, Entry $entry): void
    {
        $mutedAt = new \DateTimeImmutable('2026-11-29 12:00:00');
        $rule = new Rule($reader, RuleAction::Mute, RuleConditionKind::Words, 'effect', 'effect', $mutedAt);
        $this->entityManager()->persist($rule);
        $this->entityManager()->persist(new MutedEntry($reader, $entry, $rule, $mutedAt));
        $this->entityManager()->flush();
    }

    private function labelEntry(KernelBrowser $client, Entry $entry, User $reader): void
    {
        $label = new Label($reader, 'declared');
        $this->entityManager()->persist($label);
        $this->entityManager()->flush();
        $labelId = $label->getId();
        self::assertNotNull($labelId);
        $client->request('PUT', '/api/entries/' . $entry->requireId() . '/labels/' . $labelId);
    }

    private function forgetContentChanges(): void
    {
        $token = $this->marks()->findUnseenContentToken();
        self::assertNotNull($token);
        $this->marks()->recordContentSeen($token);
    }

    private function fetchUnreadPage(KernelBrowser $client): string
    {
        $client->request('GET', '/api/entries?view=unread&limit=100');
        self::assertResponseIsSuccessful();

        return (string) $client->getResponse()->getContent();
    }

    /** @param array<string, mixed> $body */
    private function sendJson(KernelBrowser $client, string $method, string $url, array $body): void
    {
        $client->request(
            $method,
            $url,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function showListSources(): void
    {
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);
        $settings->update(
            new InstanceSettingsUpdate(true, true, null, null, null, debugAudience: DebugAudience::Everyone),
        );
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
    }

    private function assertPatchedPageHidesTheCopy(
        KernelBrowser $client,
        User $reader,
        Subscription $subscription,
        Entry $copy,
    ): void {
        $page = $this->fetchSubscriptionPage($client, $subscription);

        self::assertSame('cache-patched', $client->getResponse()->headers->get('X-List-Source'));
        self::assertTrue($this->findIsHidden($page, $copy));
        self::assertSame(
            $this->pageJson()->buildPage(new EntryQuery(
                $reader->requireId(),
                subscriptionId: $subscription->requireId(),
                limit: EntryQuery::MAX_LIMIT,
            ))->json,
            $page,
        );
    }

    private function fetchSubscriptionPage(KernelBrowser $client, Subscription $subscription): string
    {
        $client->request('GET', '/api/entries?view=all&limit=100&subscription=' . $subscription->requireId());
        self::assertResponseIsSuccessful();

        return (string) $client->getResponse()->getContent();
    }

    /** @param list<int> $entryIds */
    private function markReadBatch(KernelBrowser $client, array $entryIds): void
    {
        $client->request(
            'POST',
            '/api/entries/mark-read-batch',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['ids' => $entryIds], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
    }

    private function findIsHidden(string $page, Entry $entry): ?bool
    {
        $decoded = json_decode($page, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['entries']);
        foreach ($decoded['entries'] as $row) {
            self::assertIsArray($row);
            if ($row['id'] === $entry->requireId()) {
                self::assertIsBool($row['isHidden']);

                return $row['isHidden'];
            }
        }

        return null;
    }

    private function pageJson(): EntryListPageJson
    {
        $pageJson = self::getContainer()->get(EntryListPageJson::class);
        self::assertInstanceOf(EntryListPageJson::class, $pageJson);

        return $pageJson;
    }
}
