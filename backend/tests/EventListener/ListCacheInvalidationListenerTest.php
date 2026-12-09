<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\User;
use App\Enum\ListCacheStore;
use App\EventListener\ListCacheInvalidationListener;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\RequiresListCacheRedis;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\NetworkFeedSubscriptions;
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
    use RequiresListCacheRedis;
    use ReadsListCacheServices;
    use SwitchesListCache;

    private const string UNREAD_PAGE = 'v=unread;s=;t=;g=;n=|desc';
    private const int DIRECT_USER_ID = 9001;
    private const string DIRECT_PAGE = '{"entries":[],"nextCursor":null}';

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
        $generation = $this->store()->readGeneration($user->requireId());

        $client->request('GET', '/api/subscriptions');
        self::assertResponseIsSuccessful();
        $this->sendJson($client, 'PATCH', '/api/entries/999999/state', ['isHidden' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson($client, 'POST', '/api/entries/mark-read-batch', ['ids' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->sendJson($client, 'POST', '/api/entries/state', ['ids' => [$entryId]]);
        self::assertResponseIsSuccessful();

        self::assertSame($generation, $this->store()->readGeneration($user->requireId()));
        self::assertNotNull($this->store()->findPage($user->requireId(), self::UNREAD_PAGE));

        $this->sendJson($client, 'POST', '/api/entries/mark-read-batch', ['ids' => [$entryId]]);
        self::assertResponseIsSuccessful();
        self::assertSame($generation + 1, $this->store()->readGeneration($user->requireId()));
    }

    public function testDeletingTheirAccountForgetsTheReadersPagesAndOpens(): void
    {
        [$client, $user] = $this->warmUnreadPage();
        $userId = $user->requireId();

        $client->request('DELETE', '/api/me');

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertNull($this->store()->findPage($userId, self::UNREAD_PAGE));
        self::assertSame([], $this->opens()->findOpenedViewKeys($userId));
        self::assertNotContains($userId, $this->opens()->findUsersWithOpens());
    }

    public function testAnAdminDeletingAReaderForgetsTheirPagesAndOpensAndEvictsTheAdminsOwn(): void
    {
        [$client, $reader] = $this->warmUnreadPage();
        $readerId = $reader->requireId();
        $admin = $this->admin();
        $adminId = $admin->requireId();
        $this->authenticate($client, $admin);
        $client->request('GET', '/api/entries?view=unread&limit=100');
        self::assertNotNull($this->store()->findPage($adminId, self::UNREAD_PAGE));
        $adminGeneration = $this->store()->readGeneration($adminId);

        $client->request('DELETE', '/api/admin/users/' . $readerId);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertNull($this->store()->findPage($readerId, self::UNREAD_PAGE));
        self::assertSame([], $this->opens()->findOpenedViewKeys($readerId));
        self::assertNotContains($readerId, $this->opens()->findUsersWithOpens());
        self::assertNull($this->store()->findPage($adminId, self::UNREAD_PAGE));
        self::assertSame($adminGeneration + 1, $this->store()->readGeneration($adminId));
    }

    public function testOffLeavesPagesAlone(): void
    {
        [$client, $user, $entryId] = $this->warmUnreadPage();
        $userId = $user->requireId();
        self::storeListCacheStore(ListCacheStore::Off);
        $this->marks()->takeDirtyUsers(100);
        $generation = $this->store()->readGeneration($userId);

        $this->sendJson($client, 'PATCH', '/api/entries/' . $entryId . '/state', ['isHidden' => true]);

        self::assertResponseIsSuccessful();
        self::assertSame($generation, $this->store()->readGeneration($userId));
        self::assertSame([], $this->marks()->takeDirtyUsers(100));
    }

    public function testDeletingAUserWhileOffStillForgetsTheirOpens(): void
    {
        [$client, $reader] = $this->warmUnreadPage();
        $readerId = $reader->requireId();
        self::assertNotSame([], $this->opens()->findOpenedViewKeys($readerId));
        $this->authenticate($client, $this->admin());
        self::storeListCacheStore(ListCacheStore::Off);

        $client->request('DELETE', '/api/admin/users/' . $readerId);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([], $this->opens()->findOpenedViewKeys($readerId));
        self::assertNotContains($readerId, $this->opens()->findUsersWithOpens());
    }

    public function testAnAnonymousWriteChangesNoPage(): void
    {
        $this->savePage();
        $request = self::buildRequest('POST', 'api_entries_mark_read_batch', '{"ids":[5]}');

        $this->listener()->onRequest(
            new RequestEvent(self::requireKernel(), $request, HttpKernelInterface::MAIN_REQUEST),
        );
        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::MAIN_REQUEST));

        self::assertSame(0, $this->store()->readGeneration(self::DIRECT_USER_ID));
        self::assertSame(self::DIRECT_PAGE, $this->store()->findPage(self::DIRECT_USER_ID, self::UNREAD_PAGE));
    }

    public function testASubRequestChangesNoPage(): void
    {
        $this->savePage();
        $request = self::buildRequest('PATCH', 'api_entries_state', '{"isHidden":true}');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, self::DIRECT_USER_ID);

        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::SUB_REQUEST));

        self::assertSame(0, $this->store()->readGeneration(self::DIRECT_USER_ID));
        self::assertSame(self::DIRECT_PAGE, $this->store()->findPage(self::DIRECT_USER_ID, self::UNREAD_PAGE));
    }

    public function testASuccessfulWriteWithAnUnparseableBodyEvicts(): void
    {
        $this->savePage();
        $request = self::buildRequest('PATCH', 'api_entries_state', '{"isHidden":');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, self::DIRECT_USER_ID);

        $this->listener()->onResponse(
            self::buildResponseEvent($request, 'not json', HttpKernelInterface::MAIN_REQUEST),
        );

        self::assertSame(1, $this->store()->readGeneration(self::DIRECT_USER_ID));
        self::assertNull($this->store()->findPage(self::DIRECT_USER_ID, self::UNREAD_PAGE));
    }

    public function testARefreshSliceThatLeavesFeedsDueKeepsThePages(): void
    {
        [, $user] = $this->warmUnreadPage();
        $generation = $this->store()->readGeneration($user->requireId());

        $this->respondToRefreshSlice($user, '{"status":"partial","remaining":3}');

        self::assertSame($generation, $this->store()->readGeneration($user->requireId()));
        self::assertNotNull($this->store()->findPage($user->requireId(), self::UNREAD_PAGE));
    }

    public function testTheSliceThatCompletesARefreshRebuildsThePagesAfterItsResponse(): void
    {
        [, $user] = $this->warmUnreadPage();
        $generation = $this->store()->readGeneration($user->requireId());
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $fresh = $fixtures->persistPost(
            $fixtures->subscribe($user, 'https://example.com/fresh.xml'),
            'fresh-post',
            '2026-10-05T00:00:00Z',
        );
        $this->marks()->takeDirtyUsers(100);

        $request = $this->respondToRefreshSlice($user, '{"status":"completed","remaining":0}');
        self::assertSame($generation, $this->store()->readGeneration($user->requireId()));

        $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

        $page = $this->store()->findPage($user->requireId(), self::UNREAD_PAGE);
        self::assertNotNull($page);
        self::assertContains($fresh->requireId(), self::readEntryIds($page));
        self::assertSame([], $this->marks()->takeDirtyUsers(100));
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
        $generation = $this->store()->readGeneration($user->requireId());

        $request = $this->respondToRefreshSlice($user, '{"status":"partial","remaining":3}');
        $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

        self::assertSame($generation, $this->store()->readGeneration($user->requireId()));
    }

    public function testARefreshThatStopsEarlyLeavesTheRebuildToTheWorker(): void
    {
        [, $user] = $this->warmUnreadPage();
        $generation = $this->store()->readGeneration($user->requireId());
        $this->marks()->takeDirtyUsers(100);

        $this->respondToRefreshSlice($user, '{"status":"aborted","remaining":3}');

        self::assertSame($generation, $this->store()->readGeneration($user->requireId()));
        self::assertContains($user->requireId(), $this->marks()->takeDirtyUsers(100));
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

    private function savePage(): void
    {
        self::requireRedisUrl();

        self::bootKernel();
        self::assertTrue(
            $this->store()->savePageIfGeneration(self::DIRECT_USER_ID, self::UNREAD_PAGE, self::DIRECT_PAGE, 0),
        );
    }

    private function listener(): ListCacheInvalidationListener
    {
        $listener = self::getContainer()->get(ListCacheInvalidationListener::class);
        self::assertInstanceOf(ListCacheInvalidationListener::class, $listener);

        return $listener;
    }

    /**
     * @return array{KernelBrowser, User, int}
     */
    private function warmUnreadPage(): array
    {
        self::requireRedisUrl();

        $client = self::createClient();
        $user = $this->signIn($client, 'quiet-requests@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $entry = $fixtures->persistPost(
            $fixtures->subscribe($user, 'https://example.com/quiet.xml'),
            'quiet-post',
            '2026-10-04T00:00:00Z',
        );
        $client->request('GET', '/api/entries?view=unread&limit=100');
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->store()->findPage($user->requireId(), self::UNREAD_PAGE));

        return [$client, $user, $entry->requireId()];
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
