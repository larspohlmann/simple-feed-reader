<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Http\ArticleSummaryJson;
use App\Http\ReaderJson;
use App\Service\Content\LinkCard\LinkArticleReader;
use App\Service\Content\Reader\ReaderUrlSignature;
use App\Service\Curation\Summary\SavedSummaries;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api')]
final readonly class SignedUrlReaderController
{
    public function __construct(
        private ReaderUrlSignature $signature,
        private ClockInterface $clock,
        private LinkArticleReader $linkArticles,
        private SavedSummaries $savedSummaries,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $readerLimiter,
        #[Target]
        private RateLimiterFactoryInterface $offlineReaderLimiter,
    ) {
    }

    #[Route('/reader', name: 'api_reader', methods: ['GET'])]
    public function reader(
        #[MapQueryParameter] string $url,
        #[MapQueryParameter] string $token,
        #[CurrentUser] User $user,
        #[MapQueryParameter(
            filter: \FILTER_VALIDATE_REGEXP,
            options: ['regexp' => '/^offline$/'],
            validationFailedStatusCode: Response::HTTP_BAD_REQUEST,
        )]
        ?string $for = null,
    ): JsonResponse {
        $this->signature->verify($url, $token);
        $this->rateLimitGuard->enforceForUser(
            $for === null ? $this->readerLimiter : $this->offlineReaderLimiter,
            $user,
        );

        return new JsonResponse([
            ...ReaderJson::one($this->linkArticles->extract($user, $url), null, $this->clock->now()),
            'aiSummary' => ArticleSummaryJson::saved($this->savedSummaries->findForLinkUrl($user, $url)),
        ]);
    }
}
