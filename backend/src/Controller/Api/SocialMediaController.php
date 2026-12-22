<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Social\StageMediaUrlRequest;
use App\Dto\Social\StageVideoQuery;
use App\Entity\User;
use App\Http\StagedMediaJson;
use App\Http\StagedVideoJson;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Social\Media\MediaStaging;
use App\Service\Social\Media\VideoStaging;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/social/media')]
final readonly class SocialMediaController
{
    public function __construct(
        private MediaStaging $mediaStaging,
        private VideoStaging $videoStaging,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $socialMediaUploadLimiter,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_social_media_bytes', methods: ['POST'])]
    public function stageBytes(#[CurrentUser] User $user, Request $request): JsonResponse
    {
        $this->rateLimitGuard->enforceForUser($this->socialMediaUploadLimiter, $user);

        $media = $this->mediaStaging->stageBytes($user, $request->getContent());

        return new JsonResponse(StagedMediaJson::from($media), Response::HTTP_CREATED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/url', name: 'api_social_media_url', methods: ['POST'])]
    public function stageUrl(
        #[CurrentUser] User $user,
        #[MapRequestPayload] StageMediaUrlRequest $request,
    ): JsonResponse {
        $this->rateLimitGuard->enforceForUser($this->socialMediaUploadLimiter, $user);

        $media = $this->mediaStaging->stageUrl($user, $request->url);

        return new JsonResponse(StagedMediaJson::from($media), Response::HTTP_CREATED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/video', name: 'api_social_media_video', methods: ['POST'])]
    public function stageVideo(
        #[CurrentUser] User $user,
        Request $request,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        StageVideoQuery $query = new StageVideoQuery(),
    ): JsonResponse {
        $this->rateLimitGuard->enforceForUser($this->socialMediaUploadLimiter, $user);
        $announcedBytes = $request->headers->get('Content-Length');

        $video = $this->videoStaging->stageVideo(
            $user,
            $query->toFacts(),
            $request->getContent(true),
            null === $announcedBytes ? null : (int) $announcedBytes,
        );

        return new JsonResponse(StagedVideoJson::from($video), Response::HTTP_CREATED);
    }
}
