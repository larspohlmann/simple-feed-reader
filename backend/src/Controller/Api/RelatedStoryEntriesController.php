<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Dto\Entry\EntryPageParameters;
use App\Dto\Entry\RelatedLinkParameters;
use App\Entity\User;
use App\Http\RelatedStoryPage;
use App\Service\Curation\Trending\RelatedStoryEntries;
use App\Service\Library\EntryList\EntryListRowEnricher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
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
        $result = $this->related->listForEntry($userId, $id, $listPage);
        $rows = $this->enricher->enrichContent($result->rows, $userId);

        return new JsonResponse($this->relatedPage->from($result->withRows($rows), $listPage->limit));
    }

    #[Route('/story-related', name: 'api_entries_story_related_link', methods: ['GET'])]
    public function forLink(
        #[CurrentUser] User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        RelatedLinkParameters $link,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        EntryPageParameters $page = new EntryPageParameters(),
    ): JsonResponse {
        $userId = $user->requireId();
        $listPage = $page->toListPage();
        $result = $this->related->listForLink($userId, $link->url, $listPage);
        $rows = $this->enricher->enrichContent($result->rows, $userId);

        return new JsonResponse($this->relatedPage->from($result->withRows($rows), $listPage->limit));
    }
}
