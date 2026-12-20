<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Social\Bluesky\Exception\BlueskyProfileHiddenException;
use App\Service\Social\Bluesky\Exception\BlueskyVideoLimitReachedException;
use App\Service\Social\Bluesky\Exception\BlueskyVideoRefusedException;
use Symfony\Component\HttpFoundation\Response;

final readonly class BlueskyProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            BlueskyProfileHiddenException::class => new MessageProblem(
                'bluesky_profile_hidden',
                'Profile hidden from logged-out readers',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            BlueskyVideoLimitReachedException::class => new MessageProblem(
                'bluesky_video_limit',
                'Bluesky takes no more video uploads right now',
                Response::HTTP_TOO_MANY_REQUESTS,
            ),
            BlueskyVideoRefusedException::class => new MessageProblem(
                'bluesky_video_refused',
                'Bluesky refused this animation',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
