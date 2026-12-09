<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Entry\EntryStatesRequest;
use App\Entity\User;
use App\Http\EntryStatesJson;
use App\Service\Library\EntryList\EntryStates;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class EntryStatesController
{
    public function __construct(
        private EntryStates $states,
        private EntryStatesJson $statesJson,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/api/entries/state', name: 'api_entries_states', methods: ['POST'])]
    public function states(
        #[CurrentUser] User $user,
        #[MapRequestPayload] EntryStatesRequest $request,
    ): JsonResponse {
        return new JsonResponse($this->statesJson->from($this->states->findForUser($user->requireId(), $request->ids)));
    }
}
