<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\User;
use App\Enum\ListCacheStore;
use App\Enum\UserChangeKind;
use App\EventListener\ListCacheInvalidationListener;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\Model\UserChangeModel;
use App\Service\Library\ListCache\Model\StoredListPageModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\StubEarlyResponse;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RouterInterface;

final class ListCacheInvalidationListenerTest extends ApiTestCase
{
    use ReadsListCacheServices;
    use SwitchesListCache;

    private const string UNREAD_PAGE = 'v=unread;s=;t=;g=;n=|desc';

    public function testEveryNeutralRouteExists(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);

        foreach (ListCacheInvalidationListener::NEUTRAL_ROUTES as $route) {
            self::assertNotNull($router->getRouteCollection()->get($route), $route);
        }
    }

    public function testGetAndFailedRequestsDoNothing(): void
    {
        [$client, $user, $entryId] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);

        $client->request('GET', '/api/subscriptions');
        self::assertResponseIsSuccessful();
        $this->sendJson($client, 'PATCH', '/api/entries/999999/state', ['isHidden' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson($client, 'POST', '/api/entries/mark-read-batch', ['ids' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->sendJson($client, 'POST', '/api/entries/state', ['ids' => [$entryId]]);
        self::assertResponseIsSuccessful();

        self::assertSame([], $this->findChanges($user));
        self::assertEquals($page, $this->findUnreadPage($user));

        $this->sendJson($client, 'POST', '/api/entries/mark-read-batch', ['ids' => [$entryId]]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->findChanges($user));
    }

    public function testAReadStateWriteRecordsOneEntryStateChangePerEntryAndMarksNoReaderDirty(): void
    {
        [$client, $user, $entryId, $otherEntryId] = $this->warmUnreadPage();
        $this->marks()->takeDirtyUsers();

        $this->sendJson($client, 'POST', '/api/entries/mark-read-batch', ['ids' => [$entryId, $otherEntryId]]);

        self::assertResponseIsSuccessful();
        self::assertSame(
            [UserChangeKind::EntryState, UserChangeKind::EntryState],
            self::collectKinds($this->findChanges($user)),
        );
        self::assertEquals(
            [new RecordedEntryStateModel($entryId, true, null), new RecordedEntryStateModel($otherEntryId, true, null)],
            self::collectEntryStates($this->findChanges($user)),
        );
        self::assertSame([], $this->marks()->takeDirtyUsers());
    }

    public function testAnyOtherWriteRecordsOneUnclassifiedChangeAndMarksTheReaderDirty(): void
    {
        [$client, $user, $entryId] = $this->warmUnreadPage();
        $this->marks()->takeDirtyUsers();

        $this->sendJson($client, 'PATCH', '/api/entries/' . $entryId . '/state', ['isFavorite' => true]);

        self::assertResponseIsSuccessful();
        self::assertSame([UserChangeKind::Unclassified], self::collectKinds($this->findChanges($user)));
        self::assertSame([$user->requireId()], $this->marks()->takeDirtyUsers());
    }

    public function testDeletingTheirAccountForgetsTheReadersOpens(): void
    {
        [$client, $user] = $this->warmUnreadPage();
        $userId = $user->requireId();

        $client->request('DELETE', '/api/me');

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertNull($this->store()->findPage($userId, self::UNREAD_PAGE));
        self::assertSame([], $this->opens()->findOpenedViewKeys($userId));
        self::assertNotContains($userId, $this->opens()->findUsersWithOpens());
    }

    public function testAnAdminDeletingAReaderForgetsTheirOpensAndRecordsTheAdminsWrite(): void
    {
        [$client, $reader] = $this->warmUnreadPage();
        $readerId = $reader->requireId();
        $admin = $this->admin();
        $this->authenticate($client, $admin);

        $client->request('DELETE', '/api/admin/users/' . $readerId);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertNull($this->store()->findPage($readerId, self::UNREAD_PAGE));
        self::assertSame([], $this->opens()->findOpenedViewKeys($readerId));
        self::assertNotContains($readerId, $this->opens()->findUsersWithOpens());
        self::assertSame([UserChangeKind::Unclassified], self::collectKinds($this->findChanges($admin)));
    }

    public function testOffStillRecordsChanges(): void
    {
        [$client, $user, $entryId] = $this->warmUnreadPage();
        self::storeListCacheStore(ListCacheStore::Off);

        $this->sendJson($client, 'PATCH', '/api/entries/' . $entryId . '/state', ['isHidden' => true]);
        self::assertResponseIsSuccessful();
        $this->sendJson($client, 'PATCH', '/api/entries/' . $entryId . '/state', ['isFavorite' => true]);
        self::assertResponseIsSuccessful();

        self::assertSame(
            [UserChangeKind::EntryState, UserChangeKind::Unclassified],
            self::collectKinds($this->findChanges($user)),
        );
    }

    public function testAnAnonymousWriteChangesNoPage(): void
    {
        self::bootKernel();
        $request = self::buildRequest('POST', 'api_entries_mark_read_batch', '{"ids":[5]}');

        $this->listener()->onRequest(
            new RequestEvent(self::requireKernel(), $request, HttpKernelInterface::MAIN_REQUEST),
        );
        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::MAIN_REQUEST));

        self::assertSame(0, $this->countAllChanges());
    }

    public function testASubRequestChangesNoPage(): void
    {
        $user = $this->bootWithReader();
        $request = self::buildRequest('PATCH', 'api_entries_state', '{"isHidden":true}');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId());

        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::SUB_REQUEST));

        self::assertSame([], $this->findChanges($user));
    }

    public function testASuccessfulWriteWithAnUnparseableBodyRecordsUnclassified(): void
    {
        $user = $this->bootWithReader();
        $request = self::buildRequest('PATCH', 'api_entries_state', '{"isHidden":');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId());

        $this->listener()->onResponse(
            self::buildResponseEvent($request, 'not json', HttpKernelInterface::MAIN_REQUEST),
        );

        self::assertSame([UserChangeKind::Unclassified], self::collectKinds($this->findChanges($user)));
    }

    public function testARefreshSliceThatLeavesFeedsDueKeepsThePages(): void
    {
        [, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);

        $this->respondToRefreshSlice($user, '{"status":"partial","remaining":3}');

        self::assertSame([], $this->findChanges($user));
        self::assertEquals($page, $this->findUnreadPage($user));
    }

    public function testTheSliceThatCompletesARefreshRebuildsThePagesAfterItsResponse(): void
    {
        [, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $fresh = $fixtures->persistPost(
            $fixtures->subscribe($user, 'https://example.com/fresh.xml'),
            'fresh-post',
            '2026-10-05T00:00:00Z',
        );
        $this->marks()->takeDirtyUsers();

        $request = $this->respondToRefreshSlice($user, '{"status":"completed","remaining":0}');
        self::assertEquals($page, $this->findUnreadPage($user));

        $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

        self::assertContains($fresh->requireId(), self::readEntryIds($this->findUnreadPage($user)->json));
        self::assertSame([], $this->marks()->takeDirtyUsers());
    }

    public function testWithoutAnEarlyResponseACompletedRefreshOnlyMarksTheReaderDirty(): void
    {
        [, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);
        $this->marks()->takeDirtyUsers();
        $this->earlyResponse()->allowsWorkAfterResponse = false;

        $request = $this->respondToRefreshSlice($user, '{"status":"completed","remaining":0}');
        $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

        self::assertEquals($page, $this->findUnreadPage($user));
        self::assertContains($user->requireId(), $this->marks()->takeDirtyUsers());
    }

    public function testTheRebuildAfterTheResponseRaisesAnExistingTimeLimit(): void
    {
        self::assertSame('300', $this->rebuildAfterResponseUnderTimeLimit('30'));
    }

    public function testTheRebuildAfterTheResponseAddsNoTimeLimitWhereNoneApplies(): void
    {
        self::assertSame('0', $this->rebuildAfterResponseUnderTimeLimit('0'));
    }

    public function testAResponseThatIsNotACompletedRefreshRebuildsNothingAfterward(): void
    {
        [, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);

        $request = $this->respondToRefreshSlice($user, '{"status":"partial","remaining":3}');
        $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

        self::assertEquals($page, $this->findUnreadPage($user));
    }

    public function testARefreshThatStopsEarlyLeavesTheRebuildToTheWorker(): void
    {
        [, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);
        $this->marks()->takeDirtyUsers();

        $this->respondToRefreshSlice($user, '{"status":"aborted","remaining":3}');

        self::assertEquals($page, $this->findUnreadPage($user));
        self::assertContains($user->requireId(), $this->marks()->takeDirtyUsers());
    }

    private function rebuildAfterResponseUnderTimeLimit(string $seconds): string
    {
        [, $user] = $this->warmUnreadPage();
        $request = $this->respondToRefreshSlice($user, '{"status":"completed","remaining":0}');
        $previous = (string) ini_get('max_execution_time');
        ini_set('max_execution_time', $seconds);
        try {
            $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

            return (string) ini_get('max_execution_time');
        } finally {
            set_time_limit((int) $previous);
        }
    }

    private function respondToRefreshSlice(User $user, string $body): Request
    {
        $request = self::buildRequest('POST', 'api_refresh', '');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId());

        $this->listener()->onResponse(self::buildResponseEvent($request, $body, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }

    /**
     * @return list<mixed>
     */
    private static function readEntryIds(string $pageJson): array
    {
        $page = json_decode($pageJson, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($page);
        self::assertIsArray($page['entries'] ?? null);

        return array_column($page['entries'], 'id');
    }

    private static function buildRequest(string $method, string $route, string $body): Request
    {
        $request = Request::create('/api/entries', $method, content: $body);
        $request->attributes->set('_route', $route);

        return $request;
    }

    private static function buildResponseEvent(Request $request, string $body, int $requestType): ResponseEvent
    {
        return new ResponseEvent(self::requireKernel(), $request, $requestType, new Response($body));
    }

    private static function requireKernel(): KernelInterface
    {
        self::assertNotNull(self::$kernel);

        return self::$kernel;
    }

    private function bootWithReader(): User
    {
        self::bootKernel();

        return $this->factory()->create('direct-listener@example.com');
    }

    /**
     * @return list<UserChangeModel>
     */
    private function findChanges(User $user): array
    {
        return $this->userChanges()->findSince($user->requireId(), 0)->changes;
    }

    private function countAllChanges(): int
    {
        $count = $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_change');
        self::assertIsNumeric($count);

        return (int) $count;
    }

    /**
     * @param list<UserChangeModel> $changes
     *
     * @return list<UserChangeKind>
     */
    private static function collectKinds(array $changes): array
    {
        return array_map(static fn (UserChangeModel $change): UserChangeKind => $change->kind, $changes);
    }

    /**
     * @param list<UserChangeModel> $changes
     *
     * @return list<?RecordedEntryStateModel>
     */
    private static function collectEntryStates(array $changes): array
    {
        return array_map(
            static fn (UserChangeModel $change): ?RecordedEntryStateModel => $change->entryState,
            $changes,
        );
    }

    private function findUnreadPage(User $user): StoredListPageModel
    {
        $page = $this->store()->findPage($user->requireId(), self::UNREAD_PAGE);
        self::assertNotNull($page);

        return $page;
    }

    private function earlyResponse(): StubEarlyResponse
    {
        $earlyResponse = self::getContainer()->get(StubEarlyResponse::class);
        self::assertInstanceOf(StubEarlyResponse::class, $earlyResponse);

        return $earlyResponse;
    }

    private function listener(): ListCacheInvalidationListener
    {
        $listener = self::getContainer()->get(ListCacheInvalidationListener::class);
        self::assertInstanceOf(ListCacheInvalidationListener::class, $listener);

        return $listener;
    }

    /**
     * @return array{KernelBrowser, User, int, int}
     */
    private function warmUnreadPage(): array
    {
        $client = self::createClient();
        self::switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $user = $this->signIn($client, 'quiet-requests@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($user, 'https://example.com/quiet.xml');
        $entry = $fixtures->persistPost($subscription, 'quiet-post', '2026-10-04T00:00:00Z');
        $otherEntry = $fixtures->persistPost($subscription, 'other-quiet-post', '2026-10-03T00:00:00Z');
        $client->request('GET', '/api/entries?view=unread&limit=100');
        self::assertResponseIsSuccessful();
        $this->findUnreadPage($user);

        return [$client, $user, $entry->requireId(), $otherEntry->requireId()];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function sendJson(KernelBrowser $client, string $method, string $url, array $body): void
    {
        $client->request(
            $method,
            $url,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );
    }
}
