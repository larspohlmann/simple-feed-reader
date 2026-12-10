<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Entry\EntryPageParameters;
use App\Dto\Entry\MarkSavedSearchesReadRequest;
use App\Entity\User;
use App\Http\ListSourceHeaders;
use App\Http\SavedSearchPage;
use App\Repository\SavedSearchListQuery;
use App\Repository\SavedSearchRepository;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Reading\SavedSearchMarkReadService;
use App\Service\Library\Search\SavedSearchEntries;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The combined saved-search list: one stream of everything the caller's saved
 * searches match. Its own endpoint because `/entries/search` answers one term
 * and `/entries`' views filter feeds, not content.
 */
#[Route('/api/entries/saved-searches')]
final readonly class SavedSearchEntriesController
{
    public function __construct(
        private SavedSearchRepository $savedSearches,
        private SavedSearchEntries $entries,
        private EntryListRowEnricher $enricher,
        private SavedSearchMarkReadService $markRead,
        private SavedSearchPage $savedSearchPage,
        private ListSourceHeaders $sourceHeaders,
    ) {
    }

    #[Route('', name: 'api_entries_saved_searches', methods: ['GET'])]
    public function list(
        #[CurrentUser] User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        EntryPageParameters $page = new EntryPageParameters(),
    ): JsonResponse {
        $userId = $user->requireId();
        $query = new SavedSearchListQuery(
            userId: $userId,
            savedSearchIds: $this->savedSearches->idsForUser($userId),
            page: $page->toListPage(),
        );
        $result = $this->entries->list($query);
        $rows = $this->enricher->enrichContent($result->rows, $userId);

        return $this->sourceHeaders->addUncachedHeaders(
            new JsonResponse($this->savedSearchPage->from($result->withRows($rows), $query->page->limit)),
        );
    }

    #[Route('/{id}', name: 'api_entries_saved_search_one', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function one(
        int $id,
        #[CurrentUser] User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        EntryPageParameters $page = new EntryPageParameters(),
    ): JsonResponse {
        $userId = $user->requireId();
        $savedSearch = $this->savedSearches->getOneForUser($userId, $id);

        $query = new SavedSearchListQuery(
            userId: $userId,
            savedSearchIds: [$savedSearch->requireId()],
            page: $page->toListPage(),
        );
        $result = $this->entries->list($query);
        $rows = $this->enricher->enrichContent($result->rows, $userId);

        return $this->sourceHeaders->addUncachedHeaders(
            new JsonResponse($this->savedSearchPage->from($result->withRows($rows), $query->page->limit)),
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route('/mark-read', name: 'api_entries_saved_searches_mark_read', methods: ['POST'])]
    public function markRead(
        #[CurrentUser] User $user,
        #[MapRequestPayload] MarkSavedSearchesReadRequest $request,
    ): JsonResponse {
        $this->markRead->mark($user, $request->until);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route(
        '/{id}/mark-read',
        name: 'api_entries_saved_search_one_mark_read',
        methods: ['POST'],
        requirements: ['id' => '\d+'],
    )]
    public function markOneRead(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] MarkSavedSearchesReadRequest $request,
    ): JsonResponse {
        $savedSearch = $this->savedSearches->getOneForUser($user->requireId(), $id);
        $this->markRead->markOne($user, $savedSearch->requireId(), $request->until);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
