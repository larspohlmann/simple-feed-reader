<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Controller\Attribute\ListCacheEffect;
use App\Entity\User;
use App\Service\Foundation\Process\EarlyResponse\EarlyResponseInterface;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Library\ListCache\DeclaredWrites;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\ListCache\ReaderWrites;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class ListCacheInvalidationListener
{
    public const string WRITING_USER_ID = '_list_cache_writing_user_id';

    private const string REBUILD_AFTER_RESPONSE = '_list_cache_rebuild_after_response';

    private const string REBUILD_STALE_AFTER_RESPONSE = '_list_cache_rebuild_stale_after_response';

    /** A reader's opened views take longer to rebuild than PHP's 30 s request limit allows on a large install (#2803). */
    private const int REBUILD_SECONDS = 300;

    public function __construct(
        private ReaderWrites $readerWrites,
        private DeclaredWrites $declaredWrites,
        private TokenStorageInterface $tokens,
        private EarlyResponseInterface $earlyResponse,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->declaredWrites->reset();
        $request = $event->getRequest();
        if (!self::isApiWrite($request)) {
            return;
        }

        $user = $this->tokens->getToken()?->getUser();
        $userId = $user instanceof User ? $user->getId() : null;
        if ($userId !== null) {
            $request->attributes->set(self::WRITING_USER_ID, $userId);
        }
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER)]
    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isApiWrite($request)) {
            return;
        }
        if (!\is_int($request->attributes->get(self::WRITING_USER_ID))) {
            return;
        }
        $declaration = $event->getAttributes(ListCacheEffect::class)[0] ?? null;
        if (!$declaration instanceof ListCacheEffect) {
            return;
        }
        $this->declaredWrites->recordDeclaredEffect($declaration->effect);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $userId = $request->attributes->get(self::WRITING_USER_ID);
        if (!$event->isMainRequest() || !\is_int($userId)) {
            return;
        }
        $effect = $this->declaredWrites->findDeclaredEffect();
        $this->declaredWrites->forgetDeclaredEffect();
        // A failed write may leave the connection broken, so its rebuild waits for the worker or cron.
        if (!$event->getResponse()->isSuccessful()) {
            $this->recordFailedWrite($userId);

            return;
        }
        $this->recordSuccessfulWrite($effect, $userId, $event);
        $this->scheduleStaleViewsRebuild($userId, $request);
    }

    // Runs once PHP-FPM has sent the response, so the write answers at once and the rebuild has its own time limit.
    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        $attributes = $event->getRequest()->attributes;
        $userId = $attributes->get(self::REBUILD_AFTER_RESPONSE);
        $staleUserId = $attributes->get(self::REBUILD_STALE_AFTER_RESPONSE);
        if (!\is_int($userId) && !\is_int($staleUserId)) {
            return;
        }
        self::extendTimeLimit();
        if (\is_int($userId)) {
            $this->readerWrites->rebuildUser($userId);

            return;
        }
        $this->readerWrites->rebuildStaleViews($staleUserId);
    }

    // Never sets a limit where none applies, as in the CLI: set_time_limit() would impose one on the whole process.
    private static function extendTimeLimit(): void
    {
        if ((int) ini_get('max_execution_time') !== 0) {
            set_time_limit(self::REBUILD_SECONDS);
        }
    }

    private function recordSuccessfulWrite(?ListCacheWriteEffect $effect, int $userId, ResponseEvent $event): void
    {
        $request = $event->getRequest();
        match ($effect) {
            ListCacheWriteEffect::None, ListCacheWriteEffect::RecordedByService => null,
            ListCacheWriteEffect::ReadState => $this->recordBatchMarkRead($userId, $request),
            ListCacheWriteEffect::Refresh => $this->settleRefreshSlice($userId, $request, $event->getResponse()),
            ListCacheWriteEffect::ReaderWide, null => $this->readerWrites->recordReaderWide($userId),
        };
    }

    private function scheduleStaleViewsRebuild(int $userId, Request $request): void
    {
        if ($this->declaredWrites->hasStaleViews() && $this->earlyResponse->allowsWorkAfterResponse()) {
            $request->attributes->set(self::REBUILD_STALE_AFTER_RESPONSE, $userId);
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

    private function recordFailedWrite(int $userId): void
    {
        if ($this->declaredWrites->hasReaderTableWrite()) {
            $this->readerWrites->recordReaderWide($userId);
        }
    }

    private function recordBatchMarkRead(int $userId, Request $request): void
    {
        $states = self::parseBatchMarkRead($request);
        if ($states === null) {
            $this->readerWrites->recordReaderWide($userId);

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
