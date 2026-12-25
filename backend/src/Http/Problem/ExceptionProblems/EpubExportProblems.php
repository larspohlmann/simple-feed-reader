<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Service\Library\EpubExport\Exception\EmptyEpubExportException;
use App\Service\Library\EpubExport\Exception\EpubExportNotFailedException;
use App\Service\Library\EpubExport\Exception\TooManyWaitingEpubExportsException;
use Symfony\Component\HttpFoundation\Response;

final readonly class EpubExportProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            EmptyEpubExportException::class => new ApiProblem(
                'epub_export_empty',
                'No article fits this export',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            TooManyWaitingEpubExportsException::class => new ApiProblem(
                'epub_exports_waiting',
                'Too many exports are waiting',
                Response::HTTP_CONFLICT,
            ),
            EpubExportNotFailedException::class => new ApiProblem(
                'epub_export_not_failed',
                'Export has not failed',
                Response::HTTP_CONFLICT,
            ),
        ];
    }
}
