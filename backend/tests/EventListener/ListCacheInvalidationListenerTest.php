<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Controller\Attribute\ListCacheEffect;
use App\Entity\User;
use App\Enum\ListCacheStore;
use App\Enum\UserChangeKind;
use App\EventListener\ListCacheInvalidationListener;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\Model\UserChangeModel;
use App\Service\Library\ListCache\ListContentWrites;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\ListCache\Model\StoredListPageModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\RecordingShutdownHooks;
use App\Tests\Support\SettingsRequests;
use App\Tests\Support\StubEarlyResponse;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class ListCacheInvalidationListenerTest extends ApiTestCase
{
    use SwitchesListCache;

    private const string UNREAD_PAGE = 'v=unread;s=;t=;g=;n=|desc';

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

    public function testAReaderWideWriteRecordsOneReaderWideChangeAndMarksTheReaderDirty(): void
    {
        [$client, $user, , , $subscriptionId] = $this->warmUnreadPage();
        $this->marks()->takeDirtyUsers();

        $this->renameSubscription($client, $subscriptionId);

        self::assertResponseIsSuccessful();
        self::assertSame([UserChangeKind::ReaderWide], self::collectKinds($this->findChanges($user)));
        self::assertSame([$user->requireId()], $this->marks()->takeDirtyUsers());
    }

    public function testANoneWriteRecordsNothing(): void
    {
        [$client] = $this->warmUnreadPage();
        $admin = $this->admin();
        $this->authenticate($client, $admin);
        $client->request('GET', '/api/entries?view=unread&limit=100');
        self::assertResponseIsSuccessful();

        $this->sendJson($client, 'PUT', '/api/admin/settings', (array) SettingsRequests::instance(
            listCacheStore: ListCacheStore::Filesystem->value,
        ));

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->findChanges($admin));
    }

    public function testAnUndeclaredWriteRecordsReaderWide(): void
    {
        $user = $this->bootWithReader();
        $request = self::buildRequest('POST', '{}');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId());

        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::MAIN_REQUEST));

        self::assertSame([UserChangeKind::ReaderWide], self::collectKinds($this->findChanges($user)));
    }

    public function testTheControllerDeclarationDecidesWhatTheResponseRecords(): void
    {
        $user = $this->bootWithReader();
        $request = $this->startWrite($user, 'POST');

        $this->listener()->onController(self::buildControllerEvent($request, HttpKernelInterface::MAIN_REQUEST));
        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::MAIN_REQUEST));

        self::assertSame([], $this->findChanges($user));
    }

    public function testASubRequestControllerDeclaresNothing(): void
    {
        $user = $this->bootWithReader();
        $request = $this->startWrite($user, 'POST');

        $this->listener()->onController(self::buildControllerEvent($request, HttpKernelInterface::SUB_REQUEST));

        self::assertSame(ListCacheWriteEffect::Undeclared, $this->declaredWrites()->readDeclaredEffect());
    }

    public function testAReadDeclaresNothing(): void
    {
        $user = $this->bootWithReader();
        $this->tokenStorage()->setToken(new UsernamePasswordToken($user, 'api', $user->getRoles()));
        $request = self::buildRequest('GET', '');
        $this->listener()->onRequest(
            new RequestEvent(self::requireKernel(), $request, HttpKernelInterface::MAIN_REQUEST),
        );

        $this->listener()->onController(self::buildControllerEvent($request, HttpKernelInterface::MAIN_REQUEST));

        self::assertFalse($request->attributes->has(ListCacheInvalidationListener::WRITING_USER_ID));
        self::assertSame(ListCacheWriteEffect::Undeclared, $this->declaredWrites()->readDeclaredEffect());
    }

    public function testAWriteRecordedForTheCallerArmsTheShutdownSafetyNetOnce(): void
    {
        $user = $this->bootWithReader();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $request = $this->startWrite($user, 'POST');

        $this->listener()->onController(self::buildReadStateControllerEvent($request));
        $this->contentWrites()->recordWrites(['entry_state']);
        $this->contentWrites()->recordWrites(['entry_label']);
        $this->shutdownHooks()->runHooks();

        self::assertCount(1, $this->shutdownHooks()->hooks);
        self::assertNotNull($this->marks()->findUnseenContentToken());
    }

    public function testTheShutdownSafetyNetDoesNothingOnceTheResponseRecordedTheWrite(): void
    {
        $user = $this->bootWithReader();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $request = $this->startWrite($user, 'POST');
        $this->listener()->onController(self::buildReadStateControllerEvent($request));
        $this->contentWrites()->recordWrites(['entry_state']);

        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::MAIN_REQUEST));
        $this->shutdownHooks()->runHooks();

        self::assertNull($this->marks()->findUnseenContentToken());
    }

    public function testAWriteThatRecordsNothingForTheCallerArmsNoShutdownSafetyNet(): void
    {
        $user = $this->bootWithReader();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $request = $this->startWrite($user, 'POST');

        $this->listener()->onController(self::buildControllerEvent($request, HttpKernelInterface::MAIN_REQUEST));

        self::assertSame([], $this->shutdownHooks()->hooks);
    }

    public function testWithTheListCacheOffNoShutdownSafetyNetIsArmed(): void
    {
        $user = $this->bootWithReader();
        $this->switchToEmptyListCacheStore(ListCacheStore::Off);
        $request = $this->startWrite($user, 'POST');

        $this->listener()->onController(self::buildReadStateControllerEvent($request));

        self::assertSame([], $this->shutdownHooks()->hooks);
    }

    public function testARecordingThatFailsLeavesTheWriteUndecidedForTheShutdownSafetyNet(): void
    {
        $user = $this->bootWithReader();
        $request = self::buildRequest('POST', '{"ids":[5]}');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId() + 1000);
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::ReadState);
        $isRejected = false;

        try {
            $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::MAIN_REQUEST));
        } catch (ForeignKeyConstraintViolationException) {
            $isRejected = true;
        }

        self::assertTrue($isRejected);
        self::assertSame(ListCacheWriteEffect::ReadState, $this->declaredWrites()->readDeclaredEffect());
    }

    public function testAnAnonymousControllerDeclaresNothing(): void
    {
        self::bootKernel();
        $request = self::buildRequest('POST', '{}');

        $this->listener()->onController(self::buildControllerEvent($request, HttpKernelInterface::MAIN_REQUEST));

        self::assertSame(ListCacheWriteEffect::Undeclared, $this->declaredWrites()->readDeclaredEffect());
    }

    public function testANewRequestForgetsTheEarlierDeclaration(): void
    {
        self::bootKernel();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::None);

        $this->listener()->onRequest(new RequestEvent(
            self::requireKernel(),
            self::buildRequest('GET', ''),
            HttpKernelInterface::MAIN_REQUEST,
        ));

        self::assertSame(ListCacheWriteEffect::Undeclared, $this->declaredWrites()->readDeclaredEffect());
    }

    public function testASubRequestKeepsTheMainRequestsDeclaration(): void
    {
        self::bootKernel();
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::None);

        $this->listener()->onRequest(new RequestEvent(
            self::requireKernel(),
            self::buildRequest('GET', ''),
            HttpKernelInterface::SUB_REQUEST,
        ));

        self::assertSame(ListCacheWriteEffect::None, $this->declaredWrites()->readDeclaredEffect());
    }

    public function testTheResponseForgetsTheDeclarationOnceItHasDecided(): void
    {
        $user = $this->bootWithReader();
        $request = $this->startWrite($user, 'POST');
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::None);

        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::MAIN_REQUEST));

        self::assertSame(ListCacheWriteEffect::Undeclared, $this->declaredWrites()->readDeclaredEffect());
    }

    public function testARejectedWriteForgetsTheDeclarationToo(): void
    {
        $user = $this->bootWithReader();
        $request = $this->startWrite($user, 'POST');
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::ReadState);

        $this->listener()->onResponse(
            self::buildFailedResponseEvent($request, Response::HTTP_UNPROCESSABLE_ENTITY),
        );

        self::assertSame(ListCacheWriteEffect::Undeclared, $this->declaredWrites()->readDeclaredEffect());
    }

    public function testAFailedDeclaredWriteAfterAReaderTableWriteRecordsReaderWide(): void
    {
        $user = $this->bootWithReader();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $request = $this->startWrite($user, 'POST');
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::RecordedByService);
        $this->contentWrites()->recordWrites(['entry_state']);

        $this->listener()->onResponse(self::buildFailedResponseEvent($request, Response::HTTP_INTERNAL_SERVER_ERROR));

        self::assertSame([UserChangeKind::ReaderWide], self::collectKinds($this->findChanges($user)));
        self::assertNull($this->marks()->findUnseenContentToken());
    }

    public function testAFailedDeclaredWriteWithoutAReaderTableWriteRecordsNothing(): void
    {
        $user = $this->bootWithReader();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $request = $this->startWrite($user, 'POST');
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::RecordedByService);

        $this->listener()->onResponse(self::buildFailedResponseEvent($request, Response::HTTP_INTERNAL_SERVER_ERROR));

        self::assertSame([], $this->findChanges($user));
        self::assertNull($this->marks()->findUnseenContentToken());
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

    public function testAnAdminDeletingAReaderForgetsTheirOpensAndRecordsNothingForTheAdmin(): void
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
        self::assertSame([], $this->findChanges($admin));
    }

    public function testOffStillRecordsChanges(): void
    {
        [$client, $user, $entryId, , $subscriptionId] = $this->warmUnreadPage();
        self::storeListCacheStore(ListCacheStore::Off);

        $this->sendJson($client, 'PATCH', '/api/entries/' . $entryId . '/state', ['isHidden' => true]);
        self::assertResponseIsSuccessful();
        $this->renameSubscription($client, $subscriptionId);
        self::assertResponseIsSuccessful();

        self::assertSame(
            [UserChangeKind::EntryState, UserChangeKind::ReaderWide],
            self::collectKinds($this->findChanges($user)),
        );
    }

    public function testAnAnonymousWriteChangesNoPage(): void
    {
        self::bootKernel();
        $request = self::buildRequest('POST', '{"ids":[5]}');

        $this->listener()->onRequest(
            new RequestEvent(self::requireKernel(), $request, HttpKernelInterface::MAIN_REQUEST),
        );
        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::MAIN_REQUEST));

        self::assertSame(0, $this->countAllChanges());
    }

    public function testASubRequestChangesNoPage(): void
    {
        $user = $this->bootWithReader();
        $request = self::buildRequest('POST', '{"ids":[5]}');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId());
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::ReadState);

        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::SUB_REQUEST));

        self::assertSame([], $this->findChanges($user));
    }

    public function testASuccessfulWriteWithAnUnparseableBodyRecordsReaderWide(): void
    {
        $user = $this->bootWithReader();
        $request = self::buildRequest('POST', '{"ids":');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId());
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::ReadState);

        $this->listener()->onResponse(
            self::buildResponseEvent($request, 'not json', HttpKernelInterface::MAIN_REQUEST),
        );

        self::assertSame([UserChangeKind::ReaderWide], self::collectKinds($this->findChanges($user)));
    }

    public function testARefreshSliceThatFetchedNothingKeepsThePagesCurrent(): void
    {
        [, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);

        $this->respondToRefreshSlice($user, '{"status":"partial","fetched":0,"remaining":3,"pruned":0}');

        self::assertSame([], $this->findChanges($user));
        self::assertEquals($page, $this->findUnreadPage($user));
    }

    public function testARefreshSliceWithoutCountersRecordsNothing(): void
    {
        [, $user] = $this->warmUnreadPage();

        $this->respondToRefreshSlice($user, '{"status":"busy"}');

        self::assertSame([], $this->findChanges($user));
    }

    public function testTheListReloadedRightAfterACompletedRefreshShowsTheEntriesItFetched(): void
    {
        [$client, $user] = $this->warmUnreadPage();
        $fresh = $this->persistFreshPost($user);

        $this->respondToRefreshSlice($user, '{"status":"completed","fetched":1,"remaining":0,"pruned":0}');

        self::assertContains($fresh, $this->readUnreadListIds($client));
    }

    public function testTheListReloadedAfterASliceThatLeavesFeedsDueShowsTheEntriesItFetched(): void
    {
        [$client, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);
        $fresh = $this->persistFreshPost($user);
        $this->marks()->takeDirtyUsers();

        $request = $this->respondToRefreshSlice($user, '{"status":"partial","fetched":1,"remaining":3,"pruned":0}');
        $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

        self::assertEquals($page, $this->findUnreadPage($user));
        self::assertContains($user->requireId(), $this->marks()->takeDirtyUsers());
        self::assertContains($fresh, $this->readUnreadListIds($client));
    }

    public function testTheListReloadedAfterARefreshThatPrunedDropsThePrunedEntries(): void
    {
        [$client, $user, $entryId] = $this->warmUnreadPage();
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM entry WHERE id = ?', [$entryId]);

        $this->respondToRefreshSlice($user, '{"status":"completed","fetched":0,"remaining":0,"pruned":1}');

        self::assertNotContains($entryId, $this->readUnreadListIds($client));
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
        [, $user] = $this->warmUnreadPage();
        $request = $this->respondToRefreshSlice($user, '{"status":"completed","remaining":0}');

        self::assertSame('300', $this->terminateUnderTimeLimit($request, '30'));
    }

    public function testTheRebuildAfterTheResponseAddsNoTimeLimitWhereNoneApplies(): void
    {
        [, $user] = $this->warmUnreadPage();
        $request = $this->respondToRefreshSlice($user, '{"status":"completed","remaining":0}');

        self::assertSame('0', $this->terminateUnderTimeLimit($request, '0'));
    }

    public function testAReaderWideWriteRebuildsTheStaleViewsAfterTheResponse(): void
    {
        [, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);

        $request = $this->respondToWrite($user, ListCacheWriteEffect::ReaderWide, '{}');
        self::assertEquals($page, $this->findUnreadPage($user));
        $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

        self::assertSame(
            $this->userChanges()->findLatestId($user->requireId()),
            $this->findUnreadPage($user)->stamp,
        );
    }

    public function testWithoutAnEarlyResponseAReaderWideWriteOnlyMarksTheReaderDirty(): void
    {
        [, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);
        $this->marks()->takeDirtyUsers();
        $this->earlyResponse()->allowsWorkAfterResponse = false;

        $request = $this->respondToWrite($user, ListCacheWriteEffect::ReaderWide, '{}');
        $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

        self::assertEquals($page, $this->findUnreadPage($user));
        self::assertContains($user->requireId(), $this->marks()->takeDirtyUsers());
    }

    public function testAFailedWriteAfterAReaderTableWriteLeavesTheRebuildToTheWorker(): void
    {
        [, $user] = $this->warmUnreadPage();
        $page = $this->findUnreadPage($user);
        $this->marks()->takeDirtyUsers();
        $request = $this->startWrite($user, 'POST');
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::RecordedByService);
        $this->contentWrites()->recordWrites(['entry_state']);

        $this->listener()->onResponse(self::buildFailedResponseEvent($request, Response::HTTP_INTERNAL_SERVER_ERROR));
        $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

        self::assertSame([UserChangeKind::ReaderWide], self::collectKinds($this->findChanges($user)));
        self::assertEquals($page, $this->findUnreadPage($user));
        self::assertContains($user->requireId(), $this->marks()->takeDirtyUsers());
    }

    public function testAReadOnlyBatchSchedulesNoRebuildAfterTheResponse(): void
    {
        $user = $this->bootWithReader();
        $request = self::buildRequest('POST', '{"ids":[5]}');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId());
        $this->declaredWrites()->recordDeclaredEffect(ListCacheWriteEffect::ReadState);

        $this->listener()->onResponse(self::buildResponseEvent($request, '{}', HttpKernelInterface::MAIN_REQUEST));

        self::assertSame([UserChangeKind::EntryState], self::collectKinds($this->findChanges($user)));
        self::assertSame(
            [ListCacheInvalidationListener::WRITING_USER_ID => $user->requireId()],
            $request->attributes->all(),
        );
    }

    public function testTheStaleRebuildRaisesAnExistingTimeLimit(): void
    {
        [, $user] = $this->warmUnreadPage();
        $request = $this->respondToWrite($user, ListCacheWriteEffect::ReaderWide, '{}');

        self::assertSame('300', $this->terminateUnderTimeLimit($request, '30'));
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

    private function renameSubscription(KernelBrowser $client, int $subscriptionId): void
    {
        $this->sendJson($client, 'PATCH', '/api/subscriptions/' . $subscriptionId, ['customTitle' => 'Renamed']);
    }

    private function startWrite(User $user, string $method): Request
    {
        $request = self::buildRequest($method, '{}');
        $this->listener()->onRequest(
            new RequestEvent(self::requireKernel(), $request, HttpKernelInterface::MAIN_REQUEST),
        );
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId());

        return $request;
    }

    private function terminateUnderTimeLimit(Request $request, string $seconds): string
    {
        $previous = (string) ini_get('max_execution_time');
        ini_set('max_execution_time', $seconds);
        try {
            $this->listener()->onTerminate(new TerminateEvent(self::requireKernel(), $request, new Response()));

            return (string) ini_get('max_execution_time');
        } finally {
            set_time_limit((int) $previous);
        }
    }

    private function persistFreshPost(User $user): int
    {
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());

        return $fixtures->persistPost(
            $fixtures->subscribe($user, 'https://example.com/fresh.xml'),
            'fresh-post',
            '2026-10-05T00:00:00Z',
        )->requireId();
    }

    /**
     * @return list<mixed>
     */
    private function readUnreadListIds(KernelBrowser $client): array
    {
        $client->request('GET', '/api/entries?view=unread&limit=100');
        self::assertResponseIsSuccessful();

        return self::readEntryIds((string) $client->getResponse()->getContent());
    }

    private function respondToRefreshSlice(User $user, string $body): Request
    {
        return $this->respondToWrite($user, ListCacheWriteEffect::Refresh, $body);
    }

    private function respondToWrite(User $user, ListCacheWriteEffect $effect, string $body): Request
    {
        $request = self::buildRequest('POST', '');
        $request->attributes->set(ListCacheInvalidationListener::WRITING_USER_ID, $user->requireId());
        $this->declaredWrites()->recordDeclaredEffect($effect);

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

    private static function buildRequest(string $method, string $body): Request
    {
        return Request::create('/api/entries', $method, content: $body);
    }

    private static function buildControllerEvent(Request $request, int $requestType): ControllerEvent
    {
        return new ControllerEvent(
            self::requireKernel(),
            [new class () {
                #[ListCacheEffect(ListCacheWriteEffect::None)]
                public function update(): Response
                {
                    return new Response();
                }
            }, 'update'],
            $request,
            $requestType,
        );
    }

    private static function buildReadStateControllerEvent(Request $request): ControllerEvent
    {
        return new ControllerEvent(
            self::requireKernel(),
            [new class () {
                #[ListCacheEffect(ListCacheWriteEffect::ReadState)]
                public function update(): Response
                {
                    return new Response();
                }
            }, 'update'],
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    private static function buildResponseEvent(Request $request, string $body, int $requestType): ResponseEvent
    {
        return new ResponseEvent(self::requireKernel(), $request, $requestType, new Response($body));
    }

    private static function buildFailedResponseEvent(Request $request, int $status): ResponseEvent
    {
        return new ResponseEvent(
            self::requireKernel(),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('{}', $status),
        );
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

    private function shutdownHooks(): RecordingShutdownHooks
    {
        $shutdownHooks = self::getContainer()->get(RecordingShutdownHooks::class);
        self::assertInstanceOf(RecordingShutdownHooks::class, $shutdownHooks);

        return $shutdownHooks;
    }

    private function tokenStorage(): TokenStorageInterface
    {
        $tokenStorage = self::getContainer()->get(TokenStorageInterface::class);
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);

        return $tokenStorage;
    }

    private function contentWrites(): ListContentWrites
    {
        $contentWrites = self::getContainer()->get(ListContentWrites::class);
        self::assertInstanceOf(ListContentWrites::class, $contentWrites);

        return $contentWrites;
    }

    private function listener(): ListCacheInvalidationListener
    {
        $listener = self::getContainer()->get(ListCacheInvalidationListener::class);
        self::assertInstanceOf(ListCacheInvalidationListener::class, $listener);

        return $listener;
    }

    /**
     * @return array{KernelBrowser, User, int, int, int}
     */
    private function warmUnreadPage(): array
    {
        $client = self::createClient();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $user = $this->signIn($client, 'quiet-requests@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($user, 'https://example.com/quiet.xml');
        $entry = $fixtures->persistPost($subscription, 'quiet-post', '2026-10-04T00:00:00Z');
        $otherEntry = $fixtures->persistPost($subscription, 'other-quiet-post', '2026-10-03T00:00:00Z');
        $client->request('GET', '/api/entries?view=unread&limit=100');
        self::assertResponseIsSuccessful();
        $this->findUnreadPage($user);

        return [$client, $user, $entry->requireId(), $otherEntry->requireId(), $subscription->requireId()];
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
