<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Curation\Summary\Exception\EmptySummaryException;
use App\Service\Curation\Summary\Exception\SummariesUnavailableException;
use App\Service\Curation\Summary\Exception\SummaryConnectionRejectedException;
use App\Service\Curation\Summary\Exception\SummaryInProgressException;
use App\Service\Curation\Summary\Exception\SummaryLinkNotFoundException;
use App\Service\Curation\Summary\Exception\SummarySourceTooShortException;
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
            SummariesUnavailableException::class => new MessageProblem(
                'summaries_unavailable',
                'Summaries are unavailable',
                Response::HTTP_CONFLICT,
            ),
            SummaryInProgressException::class => new MessageProblem(
                'summary_in_progress',
                'This summary is already being written',
                Response::HTTP_CONFLICT,
            ),
            SummaryLinkNotFoundException::class => new MessageProblem(
                'summary_link_not_found',
                'No link card for this address',
                Response::HTTP_NOT_FOUND,
            ),
            SummarySourceTooShortException::class => new MessageProblem(
                'summary_source_too_short',
                'The article is too short to summarize',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            EmptySummaryException::class => new MessageProblem(
                'summary_empty',
                'The model wrote no summary',
                Response::HTTP_BAD_GATEWAY,
            ),
        ];
    }
}
