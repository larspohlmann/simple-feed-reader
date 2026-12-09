<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Social\ConnectBlueskyRequest;
use App\Dto\Social\ConnectLemmyRequest;
use App\Dto\Social\ConnectMastodonRequest;
use App\Dto\Social\ReplaceCredentialRequest;
use App\Entity\User;
use App\Http\SocialAccountJson;
use App\Repository\PrivateFeedSyncChangeRepository;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Social\Social\SocialAccountConnector;
use App\Service\Social\Social\SocialAccountEditor;
use App\Service\Social\Social\SocialAccountForUser;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/me/social-accounts')]
final readonly class SocialAccountController
{
    public function __construct(
        private SocialAccountConnector $connector,
        private SocialAccountEditor $editor,
        private SocialAccountForUser $socialAccount,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $socialAccountLimiter,
        private SocialAccountJson $accountJson,
        private PrivateFeedSyncChangeRepository $syncChanges,
    ) {
    }

    #[Route('', name: 'api_me_social_accounts_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $accounts = $this->editor->findAccounts($user);

        $changes = $this->syncChanges->findChangesByAccount($accounts);

        return new JsonResponse($this->accountJson->list($accounts, $changes));
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/bluesky', name: 'api_me_social_accounts_connect_bluesky', methods: ['POST'])]
    public function connectBluesky(
        #[CurrentUser] User $user,
        #[MapRequestPayload] ConnectBlueskyRequest $request,
    ): JsonResponse {
        $credentials = $request->toCredentials();
        $this->rateLimitGuard->enforceForUser($this->socialAccountLimiter, $user);
        $account = $this->connector->connect($user, $credentials);

        return new JsonResponse($this->accountJson->account($account, []), Response::HTTP_CREATED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/mastodon', name: 'api_me_social_accounts_connect_mastodon', methods: ['POST'])]
    public function connectMastodon(
        #[CurrentUser] User $user,
        #[MapRequestPayload] ConnectMastodonRequest $request,
    ): JsonResponse {
        $credentials = $request->toCredentials();
        $this->rateLimitGuard->enforceForUser($this->socialAccountLimiter, $user);
        $account = $this->connector->connect($user, $credentials);

        return new JsonResponse($this->accountJson->account($account, []), Response::HTTP_CREATED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/lemmy', name: 'api_me_social_accounts_connect_lemmy', methods: ['POST'])]
    public function connectLemmy(
        #[CurrentUser] User $user,
        #[MapRequestPayload] ConnectLemmyRequest $request,
    ): JsonResponse {
        $credentials = $request->toCredentials();
        $this->rateLimitGuard->enforceForUser($this->socialAccountLimiter, $user);
        $account = $this->connector->connect($user, $credentials);

        return new JsonResponse($this->accountJson->account($account, []), Response::HTTP_CREATED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route(
        '/{id}/credential',
        name: 'api_me_social_accounts_credential',
        requirements: ['id' => '\d+'],
        methods: ['PUT'],
    )]
    public function replaceCredential(
        #[CurrentUser] User $user,
        int $id,
        #[MapRequestPayload] ReplaceCredentialRequest $request,
    ): JsonResponse {
        $account = $this->socialAccount->require($user, $id);
        $credentials = $this->connector->buildReconnectCredentials($account, $request->toReplacement());
        $this->rateLimitGuard->enforceForUser($this->socialAccountLimiter, $user);

        $account = $this->connector->reconnect($account, $credentials);

        $changes = $this->syncChanges->findChangesByAccount([$account]);

        return new JsonResponse($this->accountJson->account($account, $changes));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}/default', name: 'api_me_social_accounts_default', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function makeDefault(#[CurrentUser] User $user, int $id): JsonResponse
    {
        $this->editor->makeDefault($this->socialAccount->require($user, $id));

        return $this->list($user);
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}', name: 'api_me_social_accounts_disconnect', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function disconnect(#[CurrentUser] User $user, int $id): JsonResponse
    {
        $this->editor->disconnect($this->socialAccount->require($user, $id));

        return $this->list($user);
    }
}
