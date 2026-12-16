<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Social\LinkComposerRequest;
use App\Dto\Social\LinkPostDraftRequest;
use App\Entity\User;
use App\Http\ComposerContextJson;
use App\Http\PublishedPostJson;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Social\Publishing\LinkSharing;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/social')]
final readonly class SocialLinkPostController
{
    public function __construct(
        private LinkSharing $links,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $socialViewerLimiter,
        #[Target]
        private RateLimiterFactoryInterface $socialWritesLimiter,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/link-composer', name: 'api_social_link_composer', methods: ['POST'])]
    public function linkComposer(
        #[CurrentUser] User $user,
        #[MapRequestPayload(acceptFormat: 'json')] LinkComposerRequest $request,
    ): JsonResponse {
        $this->rateLimitGuard->enforceForUser($this->socialViewerLimiter, $user);

        $context = $this->links->prepareContext($user, $request->toLinkTarget());

        return new JsonResponse(ComposerContextJson::from($context));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/links', name: 'api_social_link', methods: ['POST'])]
    public function link(
        #[CurrentUser] User $user,
        #[MapRequestPayload] LinkPostDraftRequest $request,
    ): JsonResponse {
        $this->rateLimitGuard->enforceForUser($this->socialWritesLimiter, $user);

        $published = $this->links->publish($user, $request->toLinkTarget(), $request->toPublication());

        return new JsonResponse(PublishedPostJson::from($published), Response::HTTP_CREATED);
    }
}
