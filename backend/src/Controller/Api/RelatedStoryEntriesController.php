<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Entry\EntryPageParameters;
use App\Dto\Entry\RelatedLinkRequest;
use App\Entity\User;
use App\Http\RelatedStoryPage;
use App\Service\Curation\Trending\RelatedStoryEntries;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The other articles of the Trending stories an article or a link belongs to. */
#[Route('/api/entries')]
final readonly class RelatedStoryEntriesController
{
    public function __construct(
        private RelatedStoryEntries $related,
        private EntryListRowEnricher $enricher,
        private RelatedStoryPage $relatedPage,
    ) {
    }

    #[Route('/{id}/story-related', name: 'api_entries_story_related', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function forEntry(
        int $id,
        #[CurrentUser] User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        EntryPageParameters $page = new EntryPageParameters(),
    ): JsonResponse {
        $userId = $user->requireId();
        $listPage = $page->toListPage();
        $result = $this->related->listForEntry($user, $id, $listPage);
        $rows = $this->enricher->enrichContent($result->rows, $userId);

        return new JsonResponse($this->relatedPage->from($result->withRows($rows), $listPage->limit));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/story-related', name: 'api_entries_story_related_link', methods: ['POST'])]
    public function forLink(
        #[CurrentUser] User $user,
        #[MapRequestPayload(acceptFormat: 'json')] RelatedLinkRequest $request,
    ): JsonResponse {
        $userId = $user->requireId();
        $listPage = $request->toListPage();
        $result = $this->related->listForLink($user, $request->url, $listPage);
        $rows = $this->enricher->enrichContent($result->rows, $userId);

        return new JsonResponse($this->relatedPage->from($result->withRows($rows), $listPage->limit));
    }
}
