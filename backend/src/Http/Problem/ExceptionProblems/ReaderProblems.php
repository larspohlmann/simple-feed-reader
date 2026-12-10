<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Service\Content\Reader\Exception\ReaderUrlTokenMismatchException;
use Symfony\Component\HttpFoundation\Response;

final readonly class ReaderProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            ReaderUrlTokenMismatchException::class => ApiProblem::forStatus(Response::HTTP_NOT_FOUND),
        ];
    }
}
