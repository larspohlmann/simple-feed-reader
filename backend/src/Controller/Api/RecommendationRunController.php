<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Entity\User;
use App\Http\RecommendationRunStatusJson;
use App\Service\Curation\Recommendation\Feed\RecommendationRunStatusResolver;
use App\Service\Curation\Recommendation\Run\Model\RecommendationRunReportModel;
use App\Service\Curation\Recommendation\Run\RecommendationPollDriver;
use App\Service\Curation\Recommendation\Run\RecommendationRunCanceller;
use App\Service\Curation\Recommendation\Run\RecommendationRunPurger;
use App\Service\Curation\Recommendation\Run\RecommendationRunStarter;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The poll loop the client drives. `current` is a plain read with no limiter. Starting a run commits outbound
 * spend; ticking is the progress loop and must stay generous enough never to throttle a long run.
 */
#[Route('/api/recommendations/runs')]
final readonly class RecommendationRunController
{
    public function __construct(
        private RecommendationRunStarter $starter,
        private RecommendationPollDriver $pollDriver,
        private RecommendationRunPurger $purger,
        private RecommendationRunCanceller $canceller,
        private RecommendationRunStatusResolver $status,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $aiRecommendationsLimiter,
        #[Target]
        private RateLimiterFactoryInterface $aiRecommendationStartsLimiter,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_recommendations_start', methods: ['POST'])]
    public function start(#[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimitGuard->enforceForUser($this->aiRecommendationStartsLimiter, $user);

        return new JsonResponse(RecommendationRunStatusJson::report(
            $this->status->forReport($this->starter->start($user), $user),
        ));
    }

    /** Resumes the latest failed run; it shares the start limiter because it commits the same outbound spend. */
    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/resume', name: 'api_recommendations_resume', methods: ['POST'])]
    public function resume(#[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimitGuard->enforceForUser($this->aiRecommendationStartsLimiter, $user);

        return new JsonResponse(RecommendationRunStatusJson::report(
            $this->status->forReport($this->starter->resume($user), $user),
        ));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/tick', name: 'api_recommendations_tick', methods: ['POST'])]
    public function tick(#[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimitGuard->enforceForUser($this->aiRecommendationsLimiter, $user);

        return new JsonResponse(RecommendationRunStatusJson::report(
            $this->status->forReport($this->pollDriver->poll($user), $user),
        ));
    }

    #[Route('/current', name: 'api_recommendations_current', methods: ['GET'])]
    public function current(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(RecommendationRunStatusJson::report(
            $this->status->forReport($this->pollDriver->current($user), $user),
        ));
    }

    /** No limiter: stopping only reduces work, and throttling the way out of a spending run is backwards. */
    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/stop', name: 'api_recommendations_stop', methods: ['POST'])]
    public function stop(#[CurrentUser] User $user): JsonResponse
    {
        $this->canceller->cancel($user);

        return new JsonResponse(RecommendationRunStatusJson::report(
            $this->status->forReport($this->pollDriver->current($user), $user),
        ));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_recommendations_purge', methods: ['DELETE'])]
    public function purge(#[CurrentUser] User $user): JsonResponse
    {
        $this->purger->purge($user);

        return new JsonResponse(RecommendationRunStatusJson::report(
            $this->status->forReport(RecommendationRunReportModel::none(), $user),
        ));
    }
}
