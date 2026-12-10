<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\ExceptionProblemsInterface;
use App\Http\Problem\ProblemCatalog;
use App\Http\Problem\ResolvedProblem;
use Psr\Log\NullLogger;

final class SingleMapperCatalog
{
    public static function resolve(ExceptionProblemsInterface $mapper, \Throwable $exception): ResolvedProblem
    {
        return (new ProblemCatalog([$mapper], new NullLogger(), debug: false))->resolve($exception, '/api/test');
    }
}
