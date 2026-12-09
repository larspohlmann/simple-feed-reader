<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\Foundation\Process\EarlyResponse\EarlyResponseInterface;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Library\ListCache\ReaderWrites;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class ListCacheInvalidationListener
{
    public const array NEUTRAL_ROUTES = [
        // Answers the per-user state of listed rows; it writes nothing.
        'api_entries_states',
        // Records a browser error report in the log; no list row reads it.
        'api_client_errors',
        // Writes shared content, not the caller's state; the content-change flag rebuilds the page within a minute.
        'api_entries_complete',
    ];

    public const string WRITING_USER_ID = '_list_cache_writing_user_id';

    private const string REBUILD_AFTER_RESPONSE = '_list_cache_rebuild_after_response';

    /** A reader's opened views take longer to rebuild than PHP's 30 s request limit allows on a large install (#2803). */
    private const int REBUILD_SECONDS = 300;

    private const array READ_STATE_FIELDS = ['isHidden', 'isViewed'];

    public function __construct(
        private ReaderWrites $readerWrites,
        private TokenStorageInterface $tokens,
        private EarlyResponseInterface $earlyResponse,
    ) {
    }

    // Read before the controller runs: deleting the account nulls the entity's id by the time the response leaves.
    #[AsEventListener(event: KernelEvents::REQUEST)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isApiWrite($request)) {
            return;
        }

        $user = $this->tokens->getToken()?->getUser();
        $userId = $user instanceof User ? $user->getId() : null;
        if ($userId !== null) {
            $request->attributes->set(self::WRITING_USER_ID, $userId);
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $userId = $request->attributes->get(self::WRITING_USER_ID);
        $route = $request->attributes->getString('_route');
        $isHandled = $event->isMainRequest()
            && $event->getResponse()->isSuccessful()
            && \is_int($userId)
            && !\in_array($route, self::NEUTRAL_ROUTES, true);
        if (!$isHandled) {
            return;
        }

        match ($route) {
            'api_me_delete' => $this->readerWrites->forgetUser($userId),
            'api_admin_users_delete' => $this->forgetDeletedUser($userId, $request->attributes->getInt('id')),
            'api_refresh' => $this->settleRefreshSlice($userId, $request, $event->getResponse()),
            default => $this->recordOwnWrite($userId, $route, $event),
        };
    }

    private function forgetDeletedUser(int $adminId, int $deletedUserId): void
    {
        $this->readerWrites->forgetUser($deletedUserId);
        $this->readerWrites->recordOtherWrite($adminId);
    }

    // Runs once PHP-FPM has sent the response, so the refresh answers at once and the rebuild has its own time limit.
    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        $userId = $event->getRequest()->attributes->get(self::REBUILD_AFTER_RESPONSE);
        if (!\is_int($userId)) {
            return;
        }
        self::extendTimeLimit();
        $this->readerWrites->rebuildUser($userId);
    }

    // Never sets a limit where none applies, as in the CLI: set_time_limit() would impose one on the whole process.
    private static function extendTimeLimit(): void
    {
        if ((int) ini_get('max_execution_time') !== 0) {
            set_time_limit(self::REBUILD_SECONDS);
        }
    }

    /** A slice that leaves feeds due changes nothing on screen yet; the one that completes the run warms the pages. */
    private function settleRefreshSlice(int $userId, Request $request, Response $response): void
    {
        $isCompleted = (self::parseResponseBody($response)['status'] ?? null) === RefreshReportModel::STATUS_COMPLETED;
        if ($isCompleted && $this->earlyResponse->allowsWorkAfterResponse()) {
            $request->attributes->set(self::REBUILD_AFTER_RESPONSE, $userId);

            return;
        }
        $this->readerWrites->deferRebuild($userId);
    }

    private function recordOwnWrite(int $userId, string $route, ResponseEvent $event): void
    {
        $states = match ($route) {
            'api_entries_state' => self::parseEntryState($event->getRequest(), $event->getResponse()),
            'api_entries_mark_read_batch' => self::parseBatchMarkRead($event->getRequest()),
            default => null,
        };
        if ($states === null) {
            $this->readerWrites->recordOtherWrite($userId);

            return;
        }

        $this->readerWrites->recordReadStates($userId, $states);
    }

    private static function isApiWrite(Request $request): bool
    {
        return !$request->isMethodSafe()
            && str_starts_with($request->getPathInfo(), '/api/');
    }

    /**
     * @return list<RecordedEntryStateModel>|null null when the change reaches beyond read state, or a body is not one
     */
    private static function parseEntryState(Request $request, Response $response): ?array
    {
        $change = self::parseRequestBody($request);
        $answer = self::parseResponseBody($response);
        $state = $answer['state'] ?? null;
        if ($change === null || !\is_array($state) || self::changesMoreThanReadState($change)) {
            return null;
        }

        $isReadStateAnswer = \is_int($state['entryId'] ?? null)
            && \is_bool($state['isHidden'] ?? null)
            && \is_bool($state['isViewed'] ?? null)
            && ($state['isDeleted'] ?? null) === false;

        return $isReadStateAnswer
            ? [new RecordedEntryStateModel($state['entryId'], $state['isHidden'], $state['isViewed'])]
            : null;
    }

    /**
     * @return list<RecordedEntryStateModel>|null
     */
    private static function parseBatchMarkRead(Request $request): ?array
    {
        $ids = self::parseRequestBody($request)['ids'] ?? null;
        if (!\is_array($ids) || $ids === []) {
            return null;
        }

        $states = [];
        foreach ($ids as $id) {
            if (!\is_int($id)) {
                return null;
            }
            $states[] = new RecordedEntryStateModel($id, true, null);
        }

        return $states;
    }

    /**
     * @param array<mixed> $change
     */
    private static function changesMoreThanReadState(array $change): bool
    {
        return array_any(
            $change,
            static fn (mixed $value, int|string $field): bool => $value !== null
                && !\in_array($field, self::READ_STATE_FIELDS, true),
        );
    }

    /**
     * @return array<mixed>|null
     */
    private static function parseRequestBody(Request $request): ?array
    {
        try {
            return $request->getPayload()->all();
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @return array<mixed>|null
     */
    private static function parseResponseBody(Response $response): ?array
    {
        try {
            $decoded = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($decoded) ? $decoded : null;
    }
}
