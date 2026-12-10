<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\RateLimitProblems;
use App\Service\Foundation\RateLimit\Exception\RateLimitedException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;

final class RateLimitProblemsTest extends TestCase
{
    public function testRetryAfterHeaderIsAStringOfExactlyTheSeconds(): void
    {
        $resolved = SingleMapperCatalog::resolve(new RateLimitProblems(), new RateLimitedException(120));

        self::assertSame(['Retry-After' => '120'], $resolved->headers);
    }

    public function testAnUnrelatedExceptionIsLeftToTheCatalog(): void
    {
        self::assertSame(
            'internal_error',
            SingleMapperCatalog::resolve(new RateLimitProblems(), new \RuntimeException())->problem->type,
        );
    }
}
