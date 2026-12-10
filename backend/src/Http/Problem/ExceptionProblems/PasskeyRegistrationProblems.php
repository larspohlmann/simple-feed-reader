<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Service\Identity\Passkey\Exception\AttestationRejectedException;
use App\Service\Identity\Passkey\Exception\DuplicatePasskeyException;
use App\Service\Identity\Passkey\Exception\LastSignInMethodException;
use App\Service\Identity\Passkey\Exception\PasskeyChallengeOwnershipException;
use App\Service\Identity\Passkey\Exception\PasskeyNotFoundException;
use Symfony\Component\HttpFoundation\Response;

final readonly class PasskeyRegistrationProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            AttestationRejectedException::class => new ApiProblem(
                'passkey_attestation_rejected',
                'Passkey registration rejected',
                Response::HTTP_BAD_REQUEST,
                'The passkey could not be verified.',
            ),
            DuplicatePasskeyException::class => new ApiProblem(
                'passkey_already_registered',
                'Passkey already registered',
                Response::HTTP_CONFLICT,
                'This passkey is already registered.',
            ),
            PasskeyChallengeOwnershipException::class => new ApiProblem(
                'passkey_challenge_owner_mismatch',
                'Forbidden',
                Response::HTTP_FORBIDDEN,
                'This registration challenge was not issued to you.',
            ),
            PasskeyNotFoundException::class => new ApiProblem(
                'passkey_not_found',
                'No such passkey',
                Response::HTTP_NOT_FOUND,
            ),
            LastSignInMethodException::class => new ApiProblem(
                'passkey_last_sign_in_method',
                'Cannot remove your last sign-in method',
                Response::HTTP_CONFLICT,
                'This is your only way to sign in. Set a password or link a sign-in provider first.',
            ),
        ];
    }
}
