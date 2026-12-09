<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\Process\EarlyResponse;

use App\Service\Foundation\Process\EarlyResponse\FastCgiEarlyResponse;
use PHPUnit\Framework\TestCase;

final class FastCgiEarlyResponseTest extends TestCase
{
    public function testItAnswersWhetherThisSapiCanFinishTheResponseFirst(): void
    {
        self::assertSame(
            \function_exists('fastcgi_finish_request'),
            new FastCgiEarlyResponse()->allowsWorkAfterResponse(),
        );
    }

    public function testTheCliCannotSendAResponseFirst(): void
    {
        self::assertSame('cli', \PHP_SAPI);
        self::assertFalse(new FastCgiEarlyResponse()->allowsWorkAfterResponse());
    }
}
