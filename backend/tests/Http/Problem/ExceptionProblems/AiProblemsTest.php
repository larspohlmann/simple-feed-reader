<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\AiProblems;
use App\Service\Curation\Ai\Exception\ProviderRateLimitedException;
use App\Service\Curation\Ai\Exception\ProviderRejectedRequestException;
use App\Service\Curation\Ai\Exception\ProviderRunawayException;
use App\Service\Curation\Ai\Exception\RetryableProviderException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class AiProblemsTest extends TestCase
{
    public function testAProviderRateLimitIsAnExpectedBusyProblemWithTheWaitRoundedUp(): void
    {
        $resolved = SingleMapperCatalog::resolve(new AiProblems(), new ProviderRateLimitedException(29.2));

        self::assertSame('ai_provider_busy', $resolved->problem->type);
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $resolved->problem->status);
        self::assertSame(['Retry-After' => '30'], $resolved->headers);
        self::assertFalse($resolved->isServerFault());
    }

    public function testAWaitUnderASecondStillSaysOneSecond(): void
    {
        $resolved = SingleMapperCatalog::resolve(new AiProblems(), new ProviderRateLimitedException(0.0));

        self::assertSame(['Retry-After' => '1'], $resolved->headers);
    }

    public function testARetryableStatusWithoutRetryAfterIsBusyWithoutTheHeader(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new AiProblems(),
            new RetryableProviderException(Response::HTTP_SERVICE_UNAVAILABLE),
        );

        self::assertSame('ai_provider_busy', $resolved->problem->type);
        self::assertSame([], $resolved->headers);
    }

    public function testARetryableStatusCarriesItsRetryAfter(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new AiProblems(),
            new RetryableProviderException(Response::HTTP_TOO_MANY_REQUESTS, 12),
        );

        self::assertSame(['Retry-After' => '12'], $resolved->headers);
    }

    public function testARejectedRequestIsAProviderRefusalWithItsReason(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new AiProblems(),
            new ProviderRejectedRequestException(Response::HTTP_BAD_REQUEST, 'Context length exceeded.'),
        );

        self::assertSame('ai_provider_rejected', $resolved->problem->type);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resolved->problem->status);
        self::assertSame('Context length exceeded.', $resolved->problem->detail);
    }

    public function testARunawayIsABadGateway(): void
    {
        $resolved = SingleMapperCatalog::resolve(new AiProblems(), new ProviderRunawayException('Looped.', ''));

        self::assertSame('ai_provider_runaway', $resolved->problem->type);
        self::assertSame(Response::HTTP_BAD_GATEWAY, $resolved->problem->status);
    }
}
