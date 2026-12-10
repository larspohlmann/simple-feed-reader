<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Curation\StoryAi\Exception\WritingConnectionRejectedException;
use Symfony\Component\HttpFoundation\Response;

final readonly class StoryAiProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            WritingConnectionRejectedException::class => new MessageProblem(
                'writing_connection_rejected',
                'This connection cannot write story text',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
