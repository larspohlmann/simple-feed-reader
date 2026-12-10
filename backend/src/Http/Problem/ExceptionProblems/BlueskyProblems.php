<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Social\Bluesky\Exception\BlueskyProfileHiddenException;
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
        ];
    }
}
