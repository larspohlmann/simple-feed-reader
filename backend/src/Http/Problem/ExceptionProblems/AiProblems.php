<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Http\Problem\ResolvedProblem;
use App\Service\Curation\Ai\Exception\AiKeyUnreadableException;
use App\Service\Curation\Ai\Exception\AiNotConfiguredException;
use App\Service\Curation\Ai\Exception\ConfigurationNotFoundException;
use App\Service\Curation\Ai\Exception\CredentialsRejectedException;
use App\Service\Curation\Ai\Exception\ModelNotOfferedException;
use App\Service\Curation\Ai\Exception\ModelRequiredForActivationException;
use App\Service\Curation\Ai\Exception\ProviderRateLimitedException;
use App\Service\Curation\Ai\Exception\ProviderRejectedRequestException;
use App\Service\Curation\Ai\Exception\ProviderRunawayException;
use App\Service\Curation\Ai\Exception\ProviderUnreachableException;
use App\Service\Curation\Ai\Exception\RetryableProviderException;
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
            ProviderRejectedRequestException::class => $providerRefusal,
            ProviderRateLimitedException::class => static fn (
                ProviderRateLimitedException $exception,
            ): ResolvedProblem => self::buildBusy((int) ceil($exception->waitSeconds())),
            RetryableProviderException::class => static fn (
                RetryableProviderException $exception,
            ): ResolvedProblem => self::buildBusy($exception->retryAfterSeconds()),
            ProviderRunawayException::class => new MessageProblem(
                'ai_provider_runaway',
                'The model did not stop writing',
                Response::HTTP_BAD_GATEWAY,
            ),
        ];
    }

    /** The provider's own throttle, not ours: an expected 503, so a busy provider logs nothing. */
    private static function buildBusy(?int $retryAfterSeconds): ResolvedProblem
    {
        return ResolvedProblem::expected(
            new ApiProblem(
                'ai_provider_busy',
                'The AI provider is busy',
                Response::HTTP_SERVICE_UNAVAILABLE,
                'The AI provider asked to wait. Try again shortly.',
            ),
            null === $retryAfterSeconds ? [] : ['Retry-After' => (string) max(1, $retryAfterSeconds)],
        );
    }
}
