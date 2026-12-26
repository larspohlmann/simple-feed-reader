<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Service\Outbound\Mail\Digest\Exception\DigestImageNotFoundException;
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
            DigestImageNotFoundException::class => new MessageProblem(
                'digest_image_not_found',
                'The image is no longer stored',
                Response::HTTP_NOT_FOUND,
            ),
            TestDigestUnavailableException::class => ApiProblem::forStatus(Response::HTTP_FORBIDDEN),
        ];
    }
}
