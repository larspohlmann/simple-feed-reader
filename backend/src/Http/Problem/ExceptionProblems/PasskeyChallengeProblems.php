<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Service\Identity\Passkey\Exception\UnknownChallengeException;
use Symfony\Component\HttpFoundation\Response;

final readonly class PasskeyChallengeProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            UnknownChallengeException::class => new ApiProblem(
                'unknown_passkey_challenge',
                'Unknown or expired passkey challenge',
                Response::HTTP_BAD_REQUEST,
            ),
        ];
    }
}
