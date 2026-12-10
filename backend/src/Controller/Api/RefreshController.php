<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Entity\User;
use App\Enum\FeedGroup;
use App\Http\RefreshJson;
use App\Repository\NetworkScope;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Ingestion\Refresh\TrackedRefreshRunner;
use App\Service\Ingestion\Refresh\UserRefreshScope;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * One budgeted refresh slice over the caller's feeds, narrowed by `?feedId=`, `?tag=`, `?group=`, `?network=` or
 * `?neverFetched=1` with an optional `?feedKind=`. The client loops on `status` (busy: wait and retry; partial: call
 * again; completed: done; aborted: stop) until `remaining` is 0.
 */
final readonly class RefreshController
{
    public function __construct(
        private TrackedRefreshRunner $trackedRefreshRunner,
        private UserRefreshScope $scope,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $refreshLimiter,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::Refresh)]
    #[Route('/api/refresh', name: 'api_refresh', methods: ['POST'])]
    public function __invoke(
        #[CurrentUser] User $user,
        #[MapQueryParameter] ?int $feedId = null,
        #[MapQueryParameter] ?int $tag = null,
        #[MapQueryParameter] ?string $network = null,
        #[MapQueryParameter] ?string $feedKind = null,
        #[MapQueryParameter] ?string $group = null,
        #[MapQueryParameter] bool $neverFetched = false,
    ): JsonResponse {
        $this->rateLimitGuard->enforceForUser($this->refreshLimiter, $user);

        $networkScope = NetworkScope::fromRequestValues($network, $feedKind);
        $feedGroup = FeedGroup::fromRequestValue($group);
        $request = match (true) {
            null !== $networkScope => $this->scope->buildNetworkRequest($user->requireId(), $networkScope),
            null !== $feedGroup => $this->scope->buildFeedGroupRequest($user->requireId(), $feedGroup),
            $neverFetched => $this->scope->buildNeverFetchedRequest($user->requireId()),
            default => $this->scope->resolveRequest($user->requireId(), $feedId, $tag),
        };

        return new JsonResponse(RefreshJson::slice($this->trackedRefreshRunner->run($request)));
    }
}
