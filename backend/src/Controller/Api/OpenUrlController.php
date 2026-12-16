<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Reader\OpenUrlRequest;
use App\Entity\User;
use App\Http\OpenedUrlJson;
use App\Service\Library\EntryList\SubscribedEntryByUrl;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api')]
final readonly class OpenUrlController
{
    public function __construct(
        private SubscribedEntryByUrl $subscribedEntries,
        private OpenedUrlJson $openedUrl,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/reader/open', name: 'api_reader_open', methods: ['POST'])]
    public function open(
        #[CurrentUser] User $user,
        #[MapRequestPayload(acceptFormat: 'json')] OpenUrlRequest $request,
    ): JsonResponse {
        return new JsonResponse($this->openedUrl->from(
            $user,
            $request->url,
            $this->subscribedEntries->findEntryId($user, $request->url),
        ));
    }
}
