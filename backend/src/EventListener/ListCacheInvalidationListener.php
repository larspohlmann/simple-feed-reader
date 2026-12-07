<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\Library\ListCache\ListPageInvalidator;
use App\Service\Library\ListCache\Model\ReadStateModel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** A reader's own successful API write patches their cached list pages when it only reads entries, else evicts them. */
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

    private const array READ_METHODS = [Request::METHOD_GET, Request::METHOD_HEAD, Request::METHOD_OPTIONS];
    private const array READ_STATE_FIELDS = ['isHidden', 'isViewed'];

    public function __construct(private ListPageInvalidator $invalidator, private TokenStorageInterface $tokens)
    {
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $user = $this->findWritingUser($event);
        $route = $event->getRequest()->attributes->get('_route');
        if ($user === null || \in_array($route, self::NEUTRAL_ROUTES, true)) {
            return;
        }

        $userId = $user->requireId();
        $states = match ($route) {
            'api_entries_state' => self::parseEntryState($event->getRequest(), $event->getResponse()),
            'api_entries_mark_read_batch' => self::parseBatchMarkRead($event->getRequest()),
            default => null,
        };
        if ($states === null) {
            $this->invalidator->evictUser($userId);

            return;
        }

        $this->invalidator->patchReadStates($userId, $states);
    }

    private function findWritingUser(ResponseEvent $event): ?User
    {
        $request = $event->getRequest();
        $isWrite = $event->isMainRequest()
            && $event->getResponse()->isSuccessful()
            && !\in_array($request->getMethod(), self::READ_METHODS, true)
            && str_starts_with($request->getPathInfo(), '/api/');
        $user = $isWrite ? $this->tokens->getToken()?->getUser() : null;

        return $user instanceof User ? $user : null;
    }

    /**
     * @return array<int, ReadStateModel>|null null when the change reaches beyond read state, or a body is not one
     */
    private static function parseEntryState(Request $request, Response $response): ?array
    {
        $change = self::parseJsonObject((string) $request->getContent());
        $answer = self::parseJsonObject((string) $response->getContent());
        $state = $answer['state'] ?? null;
        if ($change === null || !\is_array($state) || self::changesMoreThanReadState($change)) {
            return null;
        }

        $isReadStateAnswer = \is_int($state['entryId'] ?? null)
            && \is_bool($state['isHidden'] ?? null)
            && \is_bool($state['isViewed'] ?? null)
            && ($state['isDeleted'] ?? null) === false;

        return $isReadStateAnswer
            ? [$state['entryId'] => new ReadStateModel($state['isHidden'], $state['isViewed'])]
            : null;
    }

    /**
     * @return array<int, ReadStateModel>|null
     */
    private static function parseBatchMarkRead(Request $request): ?array
    {
        $ids = self::parseJsonObject((string) $request->getContent())['ids'] ?? null;
        if (!\is_array($ids) || $ids === []) {
            return null;
        }

        $states = [];
        foreach ($ids as $id) {
            if (!\is_int($id)) {
                return null;
            }
            $states[$id] = new ReadStateModel(true, null);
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
    private static function parseJsonObject(string $json): ?array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($decoded) ? $decoded : null;
    }
}
