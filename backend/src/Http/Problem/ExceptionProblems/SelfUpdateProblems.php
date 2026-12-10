<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Http\Problem\ResolvedProblem;
use App\Service\Operations\SelfUpdate\Exception\MalformedUpdateStateException;
use App\Service\Operations\SelfUpdate\Exception\NoUpdateAvailableException;
use App\Service\Operations\SelfUpdate\Exception\RedisAlreadyDecidedException;
use App\Service\Operations\SelfUpdate\Exception\UpdateInProgressException;
use App\Service\Operations\SelfUpdate\Exception\UpdateRequestNotSavedException;
use App\Service\Operations\SelfUpdate\Exception\UpdaterUnavailableException;
use Symfony\Component\HttpFoundation\Response;

final readonly class SelfUpdateProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            UpdaterUnavailableException::class => static fn (
                UpdaterUnavailableException $exception,
            ): ResolvedProblem => ResolvedProblem::expected(
                new ApiProblem(
                    'updater_unavailable',
                    'The updater is not running',
                    Response::HTTP_SERVICE_UNAVAILABLE,
                    $exception->getMessage(),
                ),
            ),
            UpdateInProgressException::class => new MessageProblem(
                'update_in_progress',
                'An update is already under way',
                Response::HTTP_CONFLICT,
            ),
            NoUpdateAvailableException::class => new MessageProblem(
                'no_update_available',
                'No update available',
                Response::HTTP_CONFLICT,
            ),
            RedisAlreadyDecidedException::class => new MessageProblem(
                'redis_already_decided',
                'Redis is already decided',
                Response::HTTP_CONFLICT,
            ),
            MalformedUpdateStateException::class => new MessageProblem(
                'update_state_unreadable',
                'The update state could not be read',
                Response::HTTP_INTERNAL_SERVER_ERROR,
            ),
            UpdateRequestNotSavedException::class => new MessageProblem(
                'update_request_not_saved',
                'The update request could not be saved',
                Response::HTTP_INTERNAL_SERVER_ERROR,
            ),
        ];
    }
}
