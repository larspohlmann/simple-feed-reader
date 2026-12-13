<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Http\ArticleSiteJson;
use App\Http\ArticleSummaryJson;
use App\Http\EntryJson;
use App\Repository\EntryListRepository;
use App\Service\Content\ArticleSite\ArticleSites;
use App\Service\Content\Chapter\ChaptersOnOpen;
use App\Service\Content\Transcript\TranscriptOnOpen;
use App\Service\Curation\Summary\SavedSummaries;
use App\Service\Library\EntryList\EntryListRowEnricher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/entries')]
final readonly class EntryDetailController
{
    public function __construct(
        private EntryListRepository $entryList,
        private EntryListRowEnricher $enricher,
        private EntryJson $entryJson,
        private ChaptersOnOpen $chapters,
        private TranscriptOnOpen $transcripts,
        private SavedSummaries $savedSummaries,
        private ArticleSites $articleSites,
    ) {
    }

    #[Route('/{id}', name: 'api_entries_get', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function get(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $row = $this->entryList->getRowForUser($user->requireId(), $id);
        $row = $this->enricher->enrich([$row], $user->requireId())[0];

        return new JsonResponse([
            'entry' => $this->entryJson->detail(
                $row,
                $this->chapters->serve($row->entry),
                $this->transcripts->serve($row->entry),
            ) + ['articleSite' => ArticleSiteJson::from($this->articleSites->findSite($row->entry))],
            'completed' => $this->entryJson->completed($row),
            'aiSummary' => ArticleSummaryJson::saved($this->savedSummaries->findForEntry($user, $row->entry)),
        ]);
    }
}
