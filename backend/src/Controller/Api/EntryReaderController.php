<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Http\ReaderJson;
use App\Repository\EntryListRepository;
use App\Service\Content\Reader\EntryArticleReader;
use App\Service\Content\Reader\OriginalHeroResolver;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/entries')]
final readonly class EntryReaderController
{
    public function __construct(
        private EntryListRepository $entryList,
        private ClockInterface $clock,
        private EntryArticleReader $articleReader,
        private OriginalHeroResolver $originalHero,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $readerLimiter,
        #[Target]
        private RateLimiterFactoryInterface $offlineReaderLimiter,
    ) {
    }

    #[Route('/{id}/reader', name: 'api_entries_reader', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function reader(
        int $id,
        #[CurrentUser] User $user,
        #[MapQueryParameter(
            filter: \FILTER_VALIDATE_REGEXP,
            options: ['regexp' => '/^offline$/'],
            validationFailedStatusCode: Response::HTTP_BAD_REQUEST,
        )]
        ?string $for = null,
    ): JsonResponse {
        // Ownership is checked BEFORE the limiter so an unowned id 404s without spending the caller's reader budget.
        $entry = $this->entryList->getOneSubscribedForUser($user->requireId(), $id);

        if ($this->articleReader->hasPageToFetch($entry)) {
            $this->rateLimitGuard->enforceForUser(
                $for === null ? $this->readerLimiter : $this->offlineReaderLimiter,
                $user,
            );
        }

        return new JsonResponse(ReaderJson::one(
            $this->articleReader->read($entry),
            $this->originalHero->resolve($entry),
            $this->clock->now(),
        ));
    }
}
