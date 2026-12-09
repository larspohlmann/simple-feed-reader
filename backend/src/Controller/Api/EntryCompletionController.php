<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Entry\CompleteEntriesRequest;
use App\Entity\User;
use App\Http\EntryJson;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Social\Completion\EntryCompletion;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/entries')]
final readonly class EntryCompletionController
{
    public function __construct(
        private EntryCompletion $completion,
        private EntryListRowEnricher $enricher,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $entryCompletionLimiter,
        private EntryJson $entryJson,
    ) {
    }

    // Shared content only; the content token rebuilds every reader.
    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/complete', name: 'api_entries_complete', methods: ['POST'])]
    public function complete(
        #[CurrentUser] User $user,
        #[MapRequestPayload] CompleteEntriesRequest $request,
    ): JsonResponse {
        $this->rateLimitGuard->enforceForUser($this->entryCompletionLimiter, $user);

        $userId = $user->requireId();
        $rows = $this->enricher->enrichContent($this->completion->complete($userId, $request->ids), $userId);

        return new JsonResponse(['entries' => array_map($this->entryJson->completed(...), $rows)]);
    }
}
