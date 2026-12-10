<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\SavedSearch\CreateSavedSearchRequest;
use App\Dto\SavedSearch\UpdateSavedSearchRequest;
use App\Entity\SavedSearch;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Http\SavedSearchJson;
use App\Repository\SavedSearchNetworkInclusionRepository;
use App\Repository\SavedSearchRepository;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Search\SavedSearchEditor;
use App\Service\Library\Search\SavedSearchNetworks;
use App\Service\Library\Search\SavedSearchTallies;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/saved-searches')]
final readonly class SavedSearchController
{
    public function __construct(
        private SavedSearchRepository $savedSearches,
        private SavedSearchTallies $tallies,
        private SavedSearchEditor $editor,
        private SavedSearchNetworkInclusionRepository $includedNetworks,
        private SavedSearchNetworks $networks,
    ) {
    }

    #[Route('', name: 'api_saved_searches_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $userId = $user->requireId();
        $rows = $this->savedSearches->findForUser($userId);
        $tallies = $this->tallies->forAll($rows, $userId);

        return new JsonResponse([
            'savedSearches' => array_map(
                static fn (SavedSearch $savedSearch) => SavedSearchJson::one(
                    $savedSearch,
                    $tallies[$savedSearch->requireId()],
                ),
                $rows,
            ),
            'includedNetworks' => SocialNetwork::toValues($this->includedNetworks->findIncludedNetworks($userId)),
        ]);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_saved_searches_create', methods: ['POST'])]
    public function create(
        #[CurrentUser] User $user,
        #[MapRequestPayload] CreateSavedSearchRequest $request,
    ): JsonResponse {
        $userId = $user->requireId();
        $outcome = $this->editor->save($user, $request->toDefinition());
        $savedSearch = $outcome->savedSearch;

        return new JsonResponse(
            ['savedSearch' => SavedSearchJson::one($savedSearch, $this->tallies->forOne($savedSearch, $userId))],
            $outcome->isNew ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route(
        '/included-networks/{network}',
        name: 'api_saved_searches_include_network',
        requirements: ['network' => SocialNetwork::ROUTE_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function includeNetwork(SocialNetwork $network, #[CurrentUser] User $user): JsonResponse
    {
        $this->networks->include($user, $network);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route(
        '/included-networks/{network}',
        name: 'api_saved_searches_exclude_network',
        requirements: ['network' => SocialNetwork::ROUTE_REQUIREMENT],
        methods: ['DELETE'],
    )]
    public function excludeNetwork(SocialNetwork $network, #[CurrentUser] User $user): JsonResponse
    {
        $this->networks->exclude($user, $network);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}', name: 'api_saved_searches_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] UpdateSavedSearchRequest $request,
    ): JsonResponse {
        $userId = $user->requireId();
        $savedSearch = $this->savedSearches->getOneForUser($userId, $id);

        $this->editor->changeDigestInclusion($savedSearch, $request->includeInDigest);

        return new JsonResponse(
            ['savedSearch' => SavedSearchJson::one($savedSearch, $this->tallies->forOne($savedSearch, $userId))],
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}', name: 'api_saved_searches_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $savedSearch = $this->savedSearches->getOneForUser($user->requireId(), $id);

        $this->editor->delete($savedSearch);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
