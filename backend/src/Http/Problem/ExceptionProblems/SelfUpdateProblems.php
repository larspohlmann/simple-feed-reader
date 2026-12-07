<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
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
    public function resolve(\Throwable $exception): ?ResolvedProblem
    {
        return match (true) {
            $exception instanceof UpdaterUnavailableException => ResolvedProblem::expected(new ApiProblem(
                'updater_unavailable',
                'The updater is not running',
                Response::HTTP_SERVICE_UNAVAILABLE,
                $exception->getMessage(),
            )),
            $exception instanceof UpdateInProgressException => new ResolvedProblem(new ApiProblem(
                'update_in_progress',
                'An update is already under way',
                Response::HTTP_CONFLICT,
                $exception->getMessage(),
            )),
            $exception instanceof NoUpdateAvailableException => new ResolvedProblem(new ApiProblem(
                'no_update_available',
                'No update available',
                Response::HTTP_CONFLICT,
                $exception->getMessage(),
            )),
            $exception instanceof RedisAlreadyDecidedException => new ResolvedProblem(new ApiProblem(
                'redis_already_decided',
                'Redis is already decided',
                Response::HTTP_CONFLICT,
                $exception->getMessage(),
            )),
            $exception instanceof MalformedUpdateStateException => new ResolvedProblem(new ApiProblem(
                'update_state_unreadable',
                'The update state could not be read',
                Response::HTTP_INTERNAL_SERVER_ERROR,
                $exception->getMessage(),
            )),
            $exception instanceof UpdateRequestNotSavedException => new ResolvedProblem(new ApiProblem(
                'update_request_not_saved',
                'The update request could not be saved',
                Response::HTTP_INTERNAL_SERVER_ERROR,
                $exception->getMessage(),
            )),
            default => null,
        };
    }
}
