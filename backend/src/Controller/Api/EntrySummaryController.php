<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Summary\GenerateEntrySummaryRequest;
use App\Entity\User;
use App\Http\SummaryEventStream;
use App\Repository\EntryListRepository;
use App\Service\Curation\Summary\Model\SummaryRequestModel;
use App\Service\Curation\Summary\SummaryWriter;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/entries')]
final readonly class EntrySummaryController
{
    public function __construct(
        private EntryListRepository $entryList,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $summaryLimiter,
        private SummaryWriter $writer,
        private SummaryEventStream $eventStream,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}/summary', name: 'api_entries_summary', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function summary(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] GenerateEntrySummaryRequest $payload,
        Request $request,
    ): EventStreamResponse {
        $row = $this->entryList->getRowForUser($user->requireId(), $id);
        $this->rateLimitGuard->enforceForUser($this->summaryLimiter, $user);
        $write = $this->writer->begin(
            SummaryRequestModel::forEntry($user, $row->entry, $payload->toSource(), $payload->text),
        );

        return $this->eventStream->respond($request->getPathInfo(), $write);
    }
}
