<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Exception\InvalidCredentialsException;
use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Http\Problem\ResolvedProblem;
use App\Service\Identity\Auth\Exception\AccountNotActiveException;
use App\Service\Identity\Auth\Exception\InvalidSetupSecretException;
use App\Service\Identity\Auth\Exception\InvalidTokenException;
use App\Service\Identity\Auth\Exception\SetupUnavailableException;
use Symfony\Component\HttpFoundation\Response;

final readonly class AuthProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            InvalidCredentialsException::class => new ApiProblem(
                'invalid_credentials',
                'Invalid credentials',
                Response::HTTP_UNAUTHORIZED,
                'Email address or password is incorrect.',
            ),
            InvalidTokenException::class => new ApiProblem(
                'invalid_token',
                'Invalid token',
                Response::HTTP_BAD_REQUEST,
                'This link is invalid, already used, or expired.',
            ),
            InvalidSetupSecretException::class => new ApiProblem(
                'invalid_setup_secret',
                'Forbidden',
                Response::HTTP_FORBIDDEN,
                'The setup secret is incorrect.',
            ),
            SetupUnavailableException::class => new ApiProblem(
                'setup_unavailable',
                'Not found',
                Response::HTTP_NOT_FOUND,
                'Setup is not available.',
            ),
            AccountNotActiveException::class => static fn (
                AccountNotActiveException $exception,
            ): ResolvedProblem => new ResolvedProblem(
                new MessageProblem(
                    'account_not_active',
                    'Account not active',
                    Response::HTTP_FORBIDDEN,
                )->buildProblem($exception),
                extensions: ['accountStatus' => $exception->accountStatus],
            ),
        ];
    }
}
