<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Curation\Summary\Exception\SummaryConnectionRejectedException;
use Symfony\Component\HttpFoundation\Response;

final readonly class SummaryProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            SummaryConnectionRejectedException::class => new MessageProblem(
                'summary_connection_rejected',
                'This connection cannot write summaries',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
