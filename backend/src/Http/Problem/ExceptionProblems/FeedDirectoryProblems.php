<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Sourcing\FeedDirectory\Exception\InvalidFeedDirectoryScopeException;
use App\Service\Sourcing\FeedDirectory\Exception\UnknownFeedDirectoryCountryException;
use Symfony\Component\HttpFoundation\Response;

final readonly class FeedDirectoryProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            UnknownFeedDirectoryCountryException::class => new MessageProblem(
                'feed_directory_country_not_found',
                'Country not in the feed directory',
                Response::HTTP_NOT_FOUND,
            ),
            InvalidFeedDirectoryScopeException::class => new MessageProblem(
                'feed_directory_scope_invalid',
                'Invalid feed directory scope',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
