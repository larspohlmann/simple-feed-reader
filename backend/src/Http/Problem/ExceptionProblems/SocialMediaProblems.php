<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Http\Problem\ResolvedProblem;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\Exception\MediaTooLargeException;
use App\Service\Social\Media\Exception\MediaTypeUnsupportedException;
use App\Service\Social\Media\Exception\NotAnImageUrlException;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Exception\VideoStorageFullException;
use App\Service\Social\Media\Exception\VideoTooLargeException;
use App\Service\Social\Media\Exception\VideoUploadIncompleteException;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use Symfony\Component\HttpFoundation\Response;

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
                'This kind of file cannot be posted',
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
            MediaStillProcessingException::class => static fn (
                MediaStillProcessingException $exception,
            ): ResolvedProblem => ResolvedProblem::expected(
                new ApiProblem(
                    'social_media_processing',
                    'The network is still processing the image',
                    Response::HTTP_SERVICE_UNAVAILABLE,
                    $exception->getMessage(),
                ),
                ['Retry-After' => '30'],
            ),
            StagedMediaNotFoundException::class => new MessageProblem(
                'staged_media_not_found',
                'The file is no longer staged',
                Response::HTTP_NOT_FOUND,
            ),
            VideoTooLargeException::class => new MessageProblem(
                'social_video_too_large',
                'The video is too large',
                Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
            ),
            VideoStorageFullException::class => new MessageProblem(
                'social_video_storage_full',
                'There is no room to stage this video',
                Response::HTTP_INSUFFICIENT_STORAGE,
            ),
            VideoUploadIncompleteException::class => new MessageProblem(
                'social_video_upload_incomplete',
                'The video upload is not complete',
                Response::HTTP_CONFLICT,
            ),
        ];
    }
}
