<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Service\Identity\Passkey\Exception\AssertionRejectedException;
use App\Service\Identity\Passkey\Exception\PasskeySignInDisabledException;
use App\Service\Identity\Passkey\Exception\UnknownPasskeyCredentialException;
use Symfony\Component\HttpFoundation\Response;

final readonly class PasskeySignInProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            AssertionRejectedException::class => new ApiProblem(
                'passkey_assertion_rejected',
                'Passkey login rejected',
                Response::HTTP_UNAUTHORIZED,
                'The passkey could not be verified.',
            ),
            UnknownPasskeyCredentialException::class => new ApiProblem(
                'unknown_passkey_credential',
                'Unknown passkey',
                Response::HTTP_UNAUTHORIZED,
                'This passkey is not registered here.',
            ),
            PasskeySignInDisabledException::class => new ApiProblem(
                'passkey_sign_in_disabled',
                'Passkey sign-in is disabled',
                Response::HTTP_FORBIDDEN,
                'This instance has turned off passkey sign-in.',
            ),
        ];
    }
}
