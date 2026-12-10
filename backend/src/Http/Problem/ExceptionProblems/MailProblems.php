<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Service\Outbound\Mail\Digest\Exception\TestDigestUnavailableException;
use App\Service\Outbound\Mail\Settings\Exception\IncompleteMailConfigurationException;
use Symfony\Component\HttpFoundation\Response;

final readonly class MailProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            IncompleteMailConfigurationException::class => new MessageProblem(
                'incomplete_mail_configuration',
                'Incomplete mail configuration',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            TestDigestUnavailableException::class => ApiProblem::forStatus(Response::HTTP_FORBIDDEN),
        ];
    }
}
