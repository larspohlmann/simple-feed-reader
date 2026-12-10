<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Service\Curation\Ai\Exception\AiKeyUnreadableException;
use App\Service\Curation\Ai\Exception\AiNotConfiguredException;
use App\Service\Curation\Ai\Exception\ConfigurationNotFoundException;
use App\Service\Curation\Ai\Exception\CredentialsRejectedException;
use App\Service\Curation\Ai\Exception\ModelNotOfferedException;
use App\Service\Curation\Ai\Exception\ModelRequiredForActivationException;
use App\Service\Curation\Ai\Exception\ProviderUnreachableException;
use App\Service\Curation\Ai\Exception\TooManyConfigurationsException;
use Symfony\Component\HttpFoundation\Response;

final readonly class AiProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        $providerRefusal = new MessageProblem(
            'ai_provider_rejected',
            'The AI provider could not be used',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );

        return [
            AiNotConfiguredException::class => new ApiProblem(
                'ai_not_configured',
                'No AI provider is configured',
                Response::HTTP_NOT_FOUND,
                'Save an endpoint and an API key first.',
            ),
            ConfigurationNotFoundException::class => new ApiProblem(
                'ai_configuration_not_found',
                'AI configuration not found',
                Response::HTTP_NOT_FOUND,
                'No such AI configuration for this account.',
            ),
            TooManyConfigurationsException::class => new ApiProblem(
                'ai_configuration_limit',
                'Too many AI configurations',
                Response::HTTP_CONFLICT,
                'This account already holds the maximum number of AI configurations.',
            ),
            AiKeyUnreadableException::class => new ApiProblem(
                'ai_key_unreadable',
                'The stored API key could not be read',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'The stored API key can no longer be read. Enter it again.',
            ),
            ProviderUnreachableException::class => $providerRefusal,
            CredentialsRejectedException::class => $providerRefusal,
            ModelNotOfferedException::class => $providerRefusal,
            ModelRequiredForActivationException::class => $providerRefusal,
        ];
    }
}
