<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Service\Curation\Recommendation\Exception\NoActiveRecommendationRunException;
use App\Service\Curation\Recommendation\Exception\NoResumableRecommendationRunException;
use App\Service\Curation\Recommendation\Exception\ProfileConnectionRejectedException;
use App\Service\Curation\Recommendation\Exception\RecommendationRunActiveException;
use App\Service\Curation\Recommendation\Profile\Exception\ProfileConnectionMissingException;
use Symfony\Component\HttpFoundation\Response;

final readonly class RecommendationRunProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            NoActiveRecommendationRunException::class => new ApiProblem(
                'no_active_recommendation_run',
                'No recommendation run is active',
                Response::HTTP_CONFLICT,
                'There is nothing to stop: the run already finished.',
            ),
            NoResumableRecommendationRunException::class => new ApiProblem(
                'no_resumable_recommendation_run',
                'No recommendation run to resume',
                Response::HTTP_CONFLICT,
                'There is no failed run to resume; start a new one instead.',
            ),
            RecommendationRunActiveException::class => new ApiProblem(
                'recommendation_run_active',
                'A recommendation run is still active',
                Response::HTTP_CONFLICT,
                'Wait for the current run to finish, then try again.',
            ),
            ProfileConnectionRejectedException::class => new MessageProblem(
                'profile_connection_rejected',
                'This connection cannot build the profile',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            ProfileConnectionMissingException::class => new MessageProblem(
                'profile_connection_missing',
                'No connection can build the profile',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
