<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Service\Content\Reader\Exception\ReaderUrlTokenMismatchException;
use App\Service\Library\SavedPage\Exception\PageNotReadableException;
use Symfony\Component\HttpFoundation\Response;

final readonly class ReaderProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            ReaderUrlTokenMismatchException::class => ApiProblem::forStatus(Response::HTTP_NOT_FOUND),
            PageNotReadableException::class => new MessageProblem(
                'page_not_readable',
                'This page cannot be saved',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
