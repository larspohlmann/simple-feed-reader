<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Service\Identity\Account\Exception\LastAdminException;
use Symfony\Component\HttpFoundation\Response;

final readonly class AccountProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            LastAdminException::class => new ApiProblem(
                'last_admin',
                'Last administrator',
                Response::HTTP_CONFLICT,
                'This is the only administrator account. Promote another account first.',
            ),
        ];
    }
}
