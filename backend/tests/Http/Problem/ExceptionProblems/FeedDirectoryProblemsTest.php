<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\FeedDirectoryProblems;
use App\Service\Sourcing\FeedDirectory\Exception\InvalidFeedDirectoryScopeException;
use App\Service\Sourcing\FeedDirectory\Exception\UnknownFeedDirectoryCountryException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class FeedDirectoryProblemsTest extends TestCase
{
    public function testAnUnknownCountryIsNotFound(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new FeedDirectoryProblems(),
            new UnknownFeedDirectoryCountryException('No FR.'),
        );
        self::assertSame('feed_directory_country_not_found', $resolved->problem->type);
        self::assertSame(Response::HTTP_NOT_FOUND, $resolved->problem->status);
        self::assertSame('No FR.', $resolved->problem->detail);
    }

    public function testAnInvalidScopeIsUnprocessable(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new FeedDirectoryProblems(),
            new InvalidFeedDirectoryScopeException('Bad scope.'),
        );
        self::assertSame('feed_directory_scope_invalid', $resolved->problem->type);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resolved->problem->status);
        self::assertSame('Bad scope.', $resolved->problem->detail);
    }

    public function testOtherExceptionsPassThrough(): void
    {
        self::assertSame(
            'internal_error',
            SingleMapperCatalog::resolve(new FeedDirectoryProblems(), new \RuntimeException('x'))->problem->type,
        );
    }
}
