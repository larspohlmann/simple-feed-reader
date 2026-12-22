<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Entry\EntryPageParameters;
use App\Dto\Entry\MarkYourStreamReadRequest;
use App\Entity\User;
use App\Http\EntryPage;
use App\Http\ListSourceHeaders;
use App\Http\YourStreamTallyJson;
use App\Repository\EntryListSort;
use App\Repository\YourStreamEntryRepository;
use App\Service\Curation\YourStream\YourStreamTallyReader;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Reading\YourStreamMarkReadService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Your stream: every entry the caller's interests matched, as an entry list that can be cleared. */
#[Route('/api/entries/your-stream')]
final readonly class YourStreamEntriesController
{
    public function __construct(
        private YourStreamEntryRepository $streamEntries,
        private EntryListRowEnricher $enricher,
        private EntryPage $entryPage,
        private YourStreamMarkReadService $markRead,
        private ListSourceHeaders $sourceHeaders,
        private YourStreamTallyReader $tallies,
    ) {
    }

    #[Route('', name: 'api_entries_your_stream', methods: ['GET'])]
    public function list(
        #[CurrentUser] User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        EntryPageParameters $page = new EntryPageParameters(),
    ): JsonResponse {
        $userId = $user->requireId();
        $listPage = $page->toListPage();
        $rows = $this->enricher->enrichContent($this->streamEntries->listMembers($userId, $listPage), $userId);

        return $this->sourceHeaders->addUncachedHeaders(
            new JsonResponse($this->entryPage->from($rows, $listPage->limit, EntryListSort::PublishedDate)),
        );
    }

    #[Route('/count', name: 'api_entries_your_stream_count', methods: ['GET'])]
    public function count(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(YourStreamTallyJson::from($this->tallies->readTally($user->requireId())));
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route('/mark-read', name: 'api_entries_your_stream_mark_read', methods: ['POST'])]
    public function markRead(
        #[CurrentUser] User $user,
        #[MapRequestPayload] MarkYourStreamReadRequest $request,
    ): JsonResponse {
        $this->markRead->mark($user, $request->until);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
