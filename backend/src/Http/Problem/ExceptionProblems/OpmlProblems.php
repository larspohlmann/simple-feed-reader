<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Library\Opml\Exception\ConflictingTagChoiceException;
use App\Service\Library\Opml\Exception\InvalidOpmlException;
use Symfony\Component\HttpFoundation\Response;

final readonly class OpmlProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            InvalidOpmlException::class => new MessageProblem(
                'invalid_opml',
                'The OPML document could not be parsed',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            ConflictingTagChoiceException::class => new MessageProblem(
                'conflicting_tag_choice',
                'A feed has two tag choices',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
