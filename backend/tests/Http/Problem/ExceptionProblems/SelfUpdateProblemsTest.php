<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\SelfUpdateProblems;
use App\Service\Operations\SelfUpdate\Exception\MalformedUpdateStateException;
use App\Service\Operations\SelfUpdate\Exception\NoUpdateAvailableException;
use App\Service\Operations\SelfUpdate\Exception\UpdateInProgressException;
use App\Service\Operations\SelfUpdate\Exception\UpdateRequestNotSavedException;
use App\Service\Operations\SelfUpdate\Exception\UpdaterUnavailableException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class SelfUpdateProblemsTest extends TestCase
{
    #[DataProvider('mappedExceptions')]
    public function testMapsEachRefusalToItsProblem(\Throwable $exception, string $type, int $status): void
    {
        $resolved = SingleMapperCatalog::resolve(new SelfUpdateProblems(), $exception);

        self::assertSame($type, $resolved->problem->type);
        self::assertSame($status, $resolved->problem->status);
        self::assertSame($exception->getMessage(), $resolved->problem->detail);
    }

    /** @return iterable<string, array{\Throwable, string, int}> */
    public static function mappedExceptions(): iterable
    {
        yield 'no updater' => [
            new UpdaterUnavailableException('gone'),
            'updater_unavailable',
            Response::HTTP_SERVICE_UNAVAILABLE,
        ];
        yield 'under way' => [new UpdateInProgressException('busy'), 'update_in_progress', Response::HTTP_CONFLICT];
        yield 'up to date' => [
            new NoUpdateAvailableException('latest'),
            'no_update_available',
            Response::HTTP_CONFLICT,
        ];
        yield 'unreadable state' => [
            new MalformedUpdateStateException('status.json is not valid JSON.'),
            'update_state_unreadable',
            Response::HTTP_INTERNAL_SERVER_ERROR,
        ];
        yield 'unsaved request' => [
            new UpdateRequestNotSavedException('request.json.tmp could not be written.'),
            'update_request_not_saved',
            Response::HTTP_INTERNAL_SERVER_ERROR,
        ];
    }

    public function testAMissingUpdaterIsAnExpectedAnswerNotAServerFault(): void
    {
        $resolved = SingleMapperCatalog::resolve(new SelfUpdateProblems(), new UpdaterUnavailableException('gone'));

        self::assertFalse($resolved->isServerFault());
    }

    public function testAnUnreadableStateIsAServerFault(): void
    {
        $resolved = SingleMapperCatalog::resolve(new SelfUpdateProblems(), new MalformedUpdateStateException('broken'));

        self::assertTrue($resolved->isServerFault());
    }

    public function testOtherExceptionsPassThrough(): void
    {
        self::assertSame(
            'internal_error',
            SingleMapperCatalog::resolve(new SelfUpdateProblems(), new \RuntimeException('x'))->problem->type,
        );
    }
}
