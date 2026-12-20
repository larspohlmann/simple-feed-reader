<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Entity\User;
use App\Http\StagedMediaJson;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Social\Media\MediaStaging;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/social/media')]
final readonly class SocialMediaController
{
    public function __construct(
        private MediaStaging $mediaStaging,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $socialMediaUploadLimiter,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_social_media', methods: ['POST'])]
    public function stage(#[CurrentUser] User $user, Request $request): JsonResponse
    {
        $this->rateLimitGuard->enforceForUser($this->socialMediaUploadLimiter, $user);

        $media = str_starts_with((string) $request->headers->get('Content-Type'), 'image/')
            ? $this->mediaStaging->stageBytes($user, $request->getContent())
            : $this->mediaStaging->stageUrl($user, $request->getPayload()->getString('url'));

        return new JsonResponse(StagedMediaJson::from($media), Response::HTTP_CREATED);
    }
}
