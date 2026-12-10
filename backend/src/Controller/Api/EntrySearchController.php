<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Search\MarkSearchReadRequest;
use App\Entity\User;
use App\Http\Factory\EntrySearchRequestFactory;
use App\Http\ListSourceHeaders;
use App\Http\SearchPage;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Reading\SearchMarkReadService;
use App\Service\Library\Search\EntrySearch\EntrySearchInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/entries/search')]
final readonly class EntrySearchController
{
    public function __construct(
        private EntrySearchInterface $search,
        private EntrySearchRequestFactory $requestFactory,
        private EntryListRowEnricher $enricher,
        private SearchMarkReadService $searchMarkRead,
        private SearchPage $searchPage,
        private ListSourceHeaders $sourceHeaders,
    ) {
    }

    #[Route('', name: 'api_entries_search', methods: ['GET'])]
    public function search(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $query = $this->requestFactory->fromRequest($request, $user);
        $result = $this->search->search($query);
        $rows = $this->enricher->enrichContent($result->rows, $user->requireId());

        return $this->sourceHeaders->addUncachedHeaders(
            new JsonResponse($this->searchPage->from($result->withRows($rows), $query->limit)),
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route('/mark-read', name: 'api_entries_search_mark_read', methods: ['POST'])]
    public function markRead(
        #[CurrentUser] User $user,
        #[MapRequestPayload] MarkSearchReadRequest $request,
    ): JsonResponse {
        $this->searchMarkRead->mark($user, $request->q, $request->until);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
