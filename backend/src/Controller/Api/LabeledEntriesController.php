<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Entry\MarkLabeledReadRequest;
use App\Entity\User;
use App\Repository\LabelRepository;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Reading\LabelMarkReadService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Marks the lists under Labels read; `/api/entries?view=labeled` lists them. */
#[Route('/api/entries/labeled')]
final readonly class LabeledEntriesController
{
    public function __construct(
        private LabelRepository $labels,
        private LabelMarkReadService $markRead,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route('/mark-read', name: 'api_entries_labeled_mark_read', methods: ['POST'])]
    public function markRead(
        #[CurrentUser] User $user,
        #[MapRequestPayload] MarkLabeledReadRequest $request,
    ): JsonResponse {
        $this->markRead->mark($user, $request->until);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route(
        '/{id}/mark-read',
        name: 'api_entries_labeled_one_mark_read',
        methods: ['POST'],
        requirements: ['id' => '\d+'],
    )]
    public function markOneRead(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] MarkLabeledReadRequest $request,
    ): JsonResponse {
        $label = $this->labels->requireOneForUser($user->requireId(), $id);
        $this->markRead->markOne($user, $label, $request->until);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
