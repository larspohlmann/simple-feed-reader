<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\ResolvedProblem;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermLimitReachedException;
use App\Service\Library\Mute\Exception\MutedTermNotAHandleException;
use App\Service\Library\Mute\Exception\MutedTermTakenException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;
use Symfony\Component\HttpFoundation\Response;

final readonly class MutedTermProblems implements ExceptionProblemsInterface
{
    public function resolve(\Throwable $exception): ?ResolvedProblem
    {
        return match (true) {
            $exception instanceof MutedTermTakenException => $this->problem(
                $exception,
                'muted_term_taken',
                'Term already muted',
                Response::HTTP_CONFLICT,
            ),
            $exception instanceof MutedTermLimitReachedException => $this->problem(
                $exception,
                'muted_term_limit_reached',
                'Too many muted terms',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            $exception instanceof MutedTermNotAHandleException => $this->problem(
                $exception,
                'muted_term_not_a_handle',
                'Not an account handle',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            $exception instanceof MutedTermTooVagueException => $this->problem(
                $exception,
                'muted_term_too_vague',
                'Muted term too vague',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            $exception instanceof InvalidMutedTermException => $this->problem(
                $exception,
                'invalid_muted_term',
                'Invalid muted term',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            default => null,
        };
    }

    private function problem(\Throwable $exception, string $type, string $title, int $status): ResolvedProblem
    {
        return new ResolvedProblem(new ApiProblem($type, $title, $status, $exception->getMessage()));
    }
}
