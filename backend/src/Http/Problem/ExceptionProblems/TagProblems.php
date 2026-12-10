<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\ResolvedProblem;
use App\Service\Library\Tag\Exception\InvalidTagParentException;
use App\Service\Library\Tag\Exception\TagNameTakenException;
use Symfony\Component\HttpFoundation\Response;

final readonly class TagProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            TagNameTakenException::class => new ApiProblem(
                'tag_name_taken',
                'Tag name already in use',
                Response::HTTP_CONFLICT,
            ),
            InvalidTagParentException::class => static fn (
                InvalidTagParentException $exception,
            ): ResolvedProblem => new ResolvedProblem(
                new ApiProblem(
                    'invalid_tag_parent',
                    'Invalid parent tag',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    $exception->getMessage(),
                    ['parentId' => [$exception->getMessage()]],
                ),
            ),
        ];
    }
}
