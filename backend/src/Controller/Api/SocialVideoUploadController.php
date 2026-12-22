<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Social\StartVideoUploadRequest;
use App\Entity\User;
use App\Http\StagedVideoJson;
use App\Http\VideoUploadJson;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Social\Media\VideoUploads;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/social/media/uploads')]
final readonly class SocialVideoUploadController
{
    public function __construct(
        private VideoUploads $videoUploads,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $socialMediaUploadLimiter,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_social_video_upload_start', methods: ['POST'])]
    public function start(
        #[CurrentUser] User $user,
        #[MapRequestPayload] StartVideoUploadRequest $request,
    ): JsonResponse {
        $this->rateLimitGuard->enforceForUser($this->socialMediaUploadLimiter, $user);
        $this->videoUploads->assertAcceptedType($request->mimeType);

        $upload = $this->videoUploads->startUpload($user, $request->toFacts());

        return new JsonResponse(VideoUploadJson::from($upload), Response::HTTP_CREATED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route(
        '/{id}/chunks/{number}',
        name: 'api_social_video_upload_chunk',
        requirements: ['id' => Requirement::UUID, 'number' => '\d{1,4}'],
        methods: ['PUT'],
    )]
    public function saveChunk(#[CurrentUser] User $user, string $id, int $number, Request $request): Response
    {
        $this->videoUploads->saveChunk($user, $id, $number, $request->getContent(true));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route(
        '/{id}/finish',
        name: 'api_social_video_upload_finish',
        requirements: ['id' => Requirement::UUID],
        methods: ['POST'],
    )]
    public function finish(#[CurrentUser] User $user, string $id): JsonResponse
    {
        $video = $this->videoUploads->finishUpload($user, $id);

        return new JsonResponse(StagedVideoJson::from($video), Response::HTTP_CREATED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route(
        '/{id}',
        name: 'api_social_video_upload_remove',
        requirements: ['id' => Requirement::UUID],
        methods: ['DELETE'],
    )]
    public function remove(#[CurrentUser] User $user, string $id): Response
    {
        $this->videoUploads->removeUpload($user, $id);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
