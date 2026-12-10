<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Service\Sourcing\Catalog\Exception\InvalidCatalogDocumentException;
use Symfony\Component\HttpFoundation\Response;

final readonly class CatalogProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            InvalidCatalogDocumentException::class => ApiProblem::forStatus(Response::HTTP_UNPROCESSABLE_ENTITY),
        ];
    }
}
