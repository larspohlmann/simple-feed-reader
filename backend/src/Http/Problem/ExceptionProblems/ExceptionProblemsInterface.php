<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** One module's exceptions mapped to problem documents. */
#[AutoconfigureTag('app.exception_problems')]
interface ExceptionProblemsInterface
{
    /**
     * Rows are tried in order, so a subclass row goes above its parent's.
     *
     * @return array<class-string<\Throwable>, ApiProblem|MessageProblem|\Closure>
     */
    public function problems(): array;
}
