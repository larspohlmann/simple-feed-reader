<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Reader\ReadSignedUrlRequest;
use App\Entity\User;
use App\Http\ArticleSummaryJson;
use App\Http\ReaderJson;
use App\Service\Content\LinkCard\LinkArticleReader\LinkArticleReaderInterface;
use App\Service\Content\Reader\ReaderUrlSignature;
use App\Service\Curation\Summary\SavedSummaries;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api')]
final readonly class SignedUrlReaderController
{
    public function __construct(
        private ReaderUrlSignature $signature,
        private ClockInterface $clock,
        private LinkArticleReaderInterface $linkArticles,
        private SavedSummaries $savedSummaries,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $readerLimiter,
        #[Target]
        private RateLimiterFactoryInterface $offlineReaderLimiter,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/reader', name: 'api_reader', methods: ['POST'])]
    public function reader(
        #[CurrentUser] User $user,
        #[MapRequestPayload(acceptFormat: 'json')] ReadSignedUrlRequest $request,
    ): JsonResponse {
        $this->signature->verify($user, $request->url, $request->token);
        $this->rateLimitGuard->enforceForUser(
            $request->for === null ? $this->readerLimiter : $this->offlineReaderLimiter,
            $user,
        );

        return new JsonResponse([
            ...ReaderJson::one($this->linkArticles->extract($user, $request->url), null, $this->clock->now()),
            'aiSummary' => ArticleSummaryJson::saved($this->savedSummaries->findForLinkUrl($user, $request->url)),
        ]);
    }
}
