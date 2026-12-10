<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Service\Content\Comments\Exception\NoCommentsFeedException;
use Symfony\Component\HttpFoundation\Response;

final readonly class CommentsProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            NoCommentsFeedException::class => ApiProblem::forStatus(Response::HTTP_NOT_FOUND),
        ];
    }
}
