<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Social\PostDraftRequest;
use App\Entity\User;
use App\Http\ComposerContextJson;
use App\Http\PostDeletionJson;
use App\Http\PublishedPostJson;
use App\Http\PublishedReplyJson;
use App\Repository\EntryListRepository;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Social\Publishing\Model\ComposerKind;
use App\Service\Social\Publishing\Model\ResponseTargetModel;
use App\Service\Social\Publishing\SocialResponses;
use App\Service\Social\Social\OwnPostDeletion;
use App\Service\Social\Social\OwnReplyDeletion;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/entries')]
final readonly class EntrySocialPostController
{
    public function __construct(
        private EntryListRepository $entryList,
        private SocialResponses $responses,
        private PublishedReplyJson $publishedReplyJson,
        private OwnPostDeletion $ownPosts,
        private OwnReplyDeletion $ownReplies,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $socialViewerLimiter,
        #[Target]
        private RateLimiterFactoryInterface $socialWritesLimiter,
    ) {
    }

    #[Route(
        '/{id}/social/composer',
        name: 'api_entries_social_composer',
        methods: ['GET'],
        requirements: ['id' => '\d+'],
    )]
    public function composer(
        int $id,
        #[CurrentUser] User $user,
        #[MapQueryParameter(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ?string $address = null,
        #[MapQueryParameter(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ?int $accountId = null,
        #[MapQueryParameter(
            filter: \FILTER_VALIDATE_REGEXP,
            options: ['regexp' => '/^(reply|quote)$/'],
            validationFailedStatusCode: Response::HTTP_BAD_REQUEST,
        )]
        string $kind = 'reply',
    ): JsonResponse {
        $entry = $this->entryList->getOneSubscribedForUser($user->requireId(), $id);
        $this->rateLimitGuard->enforceForUser($this->socialViewerLimiter, $user);

        $target = new ResponseTargetModel($entry, $address, $accountId);
        $context = $this->responses->prepareContext($user, $target, ComposerKind::from($kind));

        return new JsonResponse(ComposerContextJson::from($context));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}/social/replies', name: 'api_entries_social_reply', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reply(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] PostDraftRequest $request,
        #[MapQueryParameter(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ?string $address = null,
    ): JsonResponse {
        $entry = $this->entryList->getOneSubscribedForUser($user->requireId(), $id);
        $this->rateLimitGuard->enforceForUser($this->socialWritesLimiter, $user);

        $published = $this->responses->respond(
            $user,
            $request->toTarget($entry, $address),
            ComposerKind::Reply,
            $request->toPublication(),
        );

        return new JsonResponse($this->publishedReplyJson->from($published), Response::HTTP_CREATED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route('/{id}/social/quotes', name: 'api_entries_social_quote', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function quote(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] PostDraftRequest $request,
        #[MapQueryParameter(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ?string $address = null,
    ): JsonResponse {
        $entry = $this->entryList->getOneSubscribedForUser($user->requireId(), $id);
        $this->rateLimitGuard->enforceForUser($this->socialWritesLimiter, $user);

        $published = $this->responses->respond(
            $user,
            $request->toTarget($entry, $address),
            ComposerKind::Quote,
            $request->toPublication(),
        );

        return new JsonResponse(PublishedPostJson::from($published), Response::HTTP_CREATED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route(
        '/{id}/comments/reply',
        name: 'api_entries_comment_delete_reply',
        methods: ['DELETE'],
        requirements: ['id' => '\d+'],
    )]
    public function deleteReply(
        int $id,
        #[MapQueryParameter(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] string $address,
        #[CurrentUser] User $user,
    ): JsonResponse {
        $entry = $this->entryList->getOneSubscribedForUser($user->requireId(), $id);
        $this->rateLimitGuard->enforceForUser($this->socialWritesLimiter, $user);

        $this->ownReplies->delete($user, $entry, $address);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}/post', name: 'api_entries_delete_post', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function deletePost(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $entry = $this->entryList->getOneSubscribedForUser($user->requireId(), $id);
        $this->rateLimitGuard->enforceForUser($this->socialWritesLimiter, $user);

        return new JsonResponse(PostDeletionJson::from($this->ownPosts->delete($user, $entry)));
    }
}
