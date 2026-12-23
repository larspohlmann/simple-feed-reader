<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermLimitReachedException;
use App\Service\Library\Mute\Exception\MutedTermNotAHandleException;
use App\Service\Library\Mute\Exception\MutedTermTakenException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;
use App\Service\Library\Mute\Exception\MutedTermUnknownFeedException;
use Symfony\Component\HttpFoundation\Response;

final readonly class MutedTermProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            MutedTermTakenException::class => new MessageProblem(
                'muted_term_taken',
                'Term already muted',
                Response::HTTP_CONFLICT,
            ),
            MutedTermLimitReachedException::class => new MessageProblem(
                'muted_term_limit_reached',
                'Too many muted terms',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            MutedTermNotAHandleException::class => new MessageProblem(
                'muted_term_not_a_handle',
                'Not an account handle',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            MutedTermTooVagueException::class => new MessageProblem(
                'muted_term_too_vague',
                'Muted term too vague',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            MutedTermUnknownFeedException::class => new MessageProblem(
                'muted_term_unknown_feed',
                'Unknown feed',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            InvalidMutedTermException::class => new MessageProblem(
                'invalid_muted_term',
                'Invalid muted term',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
