<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\MutedTerm\MutedTermFeedsRequest;
use App\Dto\MutedTerm\MutedTermRequest;
use App\Entity\User;
use App\Http\MutedTermJson;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermRepository;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Mute\MutedTermBackfill;
use App\Service\Library\Mute\MutedTermEditor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/me/muted-terms')]
final readonly class MutedTermController
{
    public function __construct(
        private MutedTermRepository $mutedTerms,
        private MutedEntryRepository $mutedEntries,
        private MutedTermEditor $editor,
        private MutedTermBackfill $backfill,
    ) {
    }

    #[Route('', name: 'api_muted_terms_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $userId = $user->requireId();

        return new JsonResponse(MutedTermJson::list(
            $this->mutedTerms->findForUser($userId),
            $this->mutedEntries->countHiddenByTermForUser($userId),
        ));
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('', name: 'api_muted_terms_create', methods: ['POST'])]
    public function create(
        #[CurrentUser] User $user,
        #[MapRequestPayload] MutedTermRequest $request,
    ): JsonResponse {
        $term = $this->editor->add($user, $request->toDefinition(), $request->toFeeds());
        $this->backfill->matchChosenFeedsNow($term);
        $mutedCounts = $this->mutedEntries->countHiddenByTermForUser($user->requireId());

        return new JsonResponse(
            ['term' => MutedTermJson::one($term, $mutedCounts[$term->requireId()] ?? 0)],
            Response::HTTP_CREATED,
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}', name: 'api_muted_terms_change_feeds', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function changeFeeds(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] MutedTermFeedsRequest $request,
    ): JsonResponse {
        $userId = $user->requireId();
        $term = $this->mutedTerms->requireOneForUser($userId, $id);
        $this->editor->changeFeeds($term, $request->toFeeds());
        $this->backfill->matchChosenFeedsNow($term);
        $mutedCounts = $this->mutedEntries->countHiddenByTermForUser($userId);

        return new JsonResponse(['term' => MutedTermJson::one($term, $mutedCounts[$term->requireId()] ?? 0)]);
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}', name: 'api_muted_terms_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $this->editor->remove($this->mutedTerms->requireOneForUser($user->requireId(), $id));

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
