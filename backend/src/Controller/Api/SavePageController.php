<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Reader\SaveSignedUrlRequest;
use App\Entity\User;
use App\Service\Content\Reader\ReaderUrlSignature;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\SavedPage\SavedPages;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api')]
final readonly class SavePageController
{
    public function __construct(
        private ReaderUrlSignature $signature,
        private RateLimitGuard $rateLimitGuard,
        private SavedPages $savedPages,
        #[Target]
        private RateLimiterFactoryInterface $readerLimiter,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route('/reader/save', name: 'api_reader_save', methods: ['POST'])]
    public function save(
        #[CurrentUser] User $user,
        #[MapRequestPayload(acceptFormat: 'json')] SaveSignedUrlRequest $request,
    ): JsonResponse {
        $this->signature->verify($user, $request->url, $request->token);
        $this->rateLimitGuard->enforceForUser($this->readerLimiter, $user);

        return new JsonResponse([
            'entryId' => $this->savedPages->save($user, $request->url, $request->toChange()),
        ]);
    }
}
