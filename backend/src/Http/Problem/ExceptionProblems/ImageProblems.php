<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Service\Outbound\Image\Exception\ImageUnavailableException;
use App\Service\Outbound\Image\Exception\InvalidImageUrlException;
use Symfony\Component\HttpFoundation\Response;

/** A publisher refusing an image is an expected outcome, so never a 5xx the SPA would report as breakage. */
final readonly class ImageProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            InvalidImageUrlException::class => ApiProblem::forStatus(Response::HTTP_BAD_REQUEST),
            ImageUnavailableException::class => ApiProblem::forStatus(Response::HTTP_NOT_FOUND),
        ];
    }
}
