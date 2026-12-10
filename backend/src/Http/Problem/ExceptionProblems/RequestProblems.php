<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Exception\InvalidSelectionException;
use App\Exception\ValidationException;
use App\Http\Problem\ApiProblem;
use App\Http\Problem\ResolvedProblem;
use App\Repository\Exception\RecordNotFoundException;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequestProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            ValidationException::class => static fn (
                ValidationException $exception,
            ): ResolvedProblem => new ResolvedProblem(
                new ApiProblem(
                    'validation_error',
                    'Validation failed',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    'One or more fields are invalid.',
                    $exception->errors,
                ),
            ),
            RecordNotFoundException::class => static fn (
                RecordNotFoundException $exception,
            ): ResolvedProblem => new ResolvedProblem(
                ApiProblem::forStatus(Response::HTTP_NOT_FOUND, $exception->getMessage()),
            ),
            InvalidSelectionException::class => static fn (
                InvalidSelectionException $exception,
            ): ResolvedProblem => new ResolvedProblem(
                ApiProblem::forStatus(Response::HTTP_UNPROCESSABLE_ENTITY, $exception->getMessage()),
            ),
        ];
    }
}
