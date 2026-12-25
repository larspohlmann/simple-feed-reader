<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Label\LabelChangeRequest;
use App\Dto\Label\LabelNameRequest;
use App\Dto\Label\ReorderLabelsRequest;
use App\Entity\User;
use App\Http\FullReplacePayload;
use App\Http\LabelJson;
use App\Repository\LabelRepository;
use App\Service\Library\Label\LabelEditor;
use App\Service\Library\Label\LabelOrdering;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/labels')]
final readonly class LabelController
{
    public function __construct(
        private LabelRepository $labels,
        private LabelEditor $editor,
        private LabelOrdering $ordering,
    ) {
    }

    #[Route('', name: 'api_labels_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(LabelJson::tallies($this->labels->countTalliesForUser($user->requireId())));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_labels_create', methods: ['POST'])]
    public function create(#[CurrentUser] User $user, #[MapRequestPayload] LabelNameRequest $request): JsonResponse
    {
        return new JsonResponse(
            ['label' => LabelJson::one($this->editor->create($user, $request->toName()))],
            Response::HTTP_CREATED,
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/reorder', name: 'api_labels_reorder', methods: ['PATCH'])]
    public function reorder(#[CurrentUser] User $user, #[MapRequestPayload] ReorderLabelsRequest $request): JsonResponse
    {
        $this->ordering->reorder($user, $request->collection, $request->labelIds);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}', name: 'api_labels_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload(serializationContext: FullReplacePayload::CONTEXT)] LabelChangeRequest $request,
    ): JsonResponse {
        $label = $this->labels->requireOneForUser($user->requireId(), $id);

        $this->editor->edit($label, $request->toChange());

        return new JsonResponse(['label' => LabelJson::one($label)]);
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route('/{id}', name: 'api_labels_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $this->editor->delete($this->labels->requireOneForUser($user->requireId(), $id));

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
