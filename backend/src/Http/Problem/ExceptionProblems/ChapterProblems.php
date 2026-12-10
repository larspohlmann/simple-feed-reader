<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\ResolvedProblem;
use App\Service\Content\Chapter\Exception\EmbedDescriptionUnreachableException;
use Symfony\Component\HttpFoundation\Response;

final readonly class ChapterProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            EmbedDescriptionUnreachableException::class => static fn (
                EmbedDescriptionUnreachableException $exception,
            ): ResolvedProblem => ResolvedProblem::expected(
                ApiProblem::forStatus(Response::HTTP_SERVICE_UNAVAILABLE),
            ),
        ];
    }
}
