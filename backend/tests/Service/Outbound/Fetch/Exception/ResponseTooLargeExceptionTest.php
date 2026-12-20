<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\Exception;

use App\Service\Outbound\Fetch\Exception\ResponseTooLargeException;
use App\Service\Outbound\Fetch\Model\ResponseSizeLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResponseTooLargeExceptionTest extends TestCase
{
    /** @return iterable<string, array{ResponseSizeLimit}> */
    public static function limits(): iterable
    {
        foreach (ResponseSizeLimit::cases() as $limit) {
            yield $limit->name => [$limit];
        }
    }

    #[DataProvider('limits')]
    public function testAResponseExactlyAtTheLimitPasses(ResponseSizeLimit $limit): void
    {
        $this->expectNotToPerformAssertions();

        ResponseTooLargeException::throwIfExceeded($limit, $limit->bytes());
    }

    #[DataProvider('limits')]
    public function testOneByteOverTheLimitIsRefused(ResponseSizeLimit $limit): void
    {
        $this->expectException(ResponseTooLargeException::class);

        ResponseTooLargeException::throwIfExceeded($limit, $limit->bytes() + 1);
    }

    public function testTheMessageNamesTheUrlAndTheLimitInMegabytes(): void
    {
        $this->expectExceptionMessage('https://feeds.example/rss: the response is larger than the 20 MB limit');

        ResponseTooLargeException::throwIfExceeded(ResponseSizeLimit::Feed, 20_000_001, 'https://feeds.example/rss');
    }

    public function testWithoutAUrlTheMessageIsTheReasonAlone(): void
    {
        $this->expectExceptionMessageMatches('/^the response is larger than the 5 MB limit$/');

        ResponseTooLargeException::throwIfExceeded(ResponseSizeLimit::Download, 5_000_001);
    }

    public function testASmallLimitIsNamedInKilobytes(): void
    {
        $this->expectExceptionMessageMatches('/^the response is larger than the 64 kB limit$/');

        ResponseTooLargeException::throwIfExceeded(ResponseSizeLimit::ChapterFile, 64_001);
    }

    public function testAByteCapExactlyReachedPasses(): void
    {
        $this->expectNotToPerformAssertions();

        ResponseTooLargeException::throwIfBytesExceeded(3_145_728, 3_145_728);
    }

    public function testOneByteOverAByteCapIsRefusedInTheSameMessageFormat(): void
    {
        $this->expectExceptionMessageMatches('/^the response is larger than the 3145728 bytes limit$/');

        ResponseTooLargeException::throwIfBytesExceeded(3_145_728, 3_145_729);
    }
}
