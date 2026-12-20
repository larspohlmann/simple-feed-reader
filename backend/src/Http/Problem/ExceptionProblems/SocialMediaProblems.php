<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Social\Media\Exception\MediaTooLargeException;
use App\Service\Social\Media\Exception\MediaTypeUnsupportedException;
use App\Service\Social\Media\Exception\NotAnImageUrlException;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use Symfony\Component\HttpFoundation\Response;

/** What staging an image for a post can end in. */
final readonly class SocialMediaProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            MediaTooLargeException::class => new MessageProblem(
                'social_media_too_large',
                'The image is too large',
                Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
            ),
            MediaTypeUnsupportedException::class => new MessageProblem(
                'social_media_unsupported',
                'This kind of image cannot be posted',
                Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
            ),
            NotAnImageUrlException::class => new MessageProblem(
                'social_media_not_an_image',
                'The address is not an image',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            SocialMediaRefusedException::class => new MessageProblem(
                'social_media_refused',
                'This network does not take these images',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            StagedMediaNotFoundException::class => new MessageProblem(
                'staged_media_not_found',
                'The image is no longer staged',
                Response::HTTP_NOT_FOUND,
            ),
        ];
    }
}
