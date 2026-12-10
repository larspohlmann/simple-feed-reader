<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Sourcing\Preview\Exception\FeedPreviewException;
use Symfony\Component\HttpFoundation\Response;

final readonly class PreviewProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            FeedPreviewException::class => new MessageProblem(
                'feed_preview_failed',
                'Feed preview failed',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
