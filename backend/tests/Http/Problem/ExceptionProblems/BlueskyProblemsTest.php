<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\BlueskyProblems;
use App\Service\Social\Bluesky\Exception\BlueskyProfileHiddenException;
use App\Service\Social\Bluesky\Exception\BlueskyVideoLimitReachedException;
use App\Service\Social\Bluesky\Exception\BlueskyVideoRefusedException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class BlueskyProblemsTest extends TestCase
{
    public function testAHiddenProfileIsAnUnprocessableRequestThatSaysWhatToDo(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new BlueskyProblems(),
            new BlueskyProfileHiddenException('Connect a Bluesky account.'),
        );
        self::assertSame('bluesky_profile_hidden', $resolved->problem->type);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resolved->problem->status);
        self::assertSame('Profile hidden from logged-out readers', $resolved->problem->title);
        self::assertSame('Connect a Bluesky account.', $resolved->problem->detail);
    }

    public function testTheVideoLimitIsATooManyRequestsProblem(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new BlueskyProblems(),
            new BlueskyVideoLimitReachedException('Bluesky takes no more video uploads right now.'),
        );
        self::assertSame('bluesky_video_limit', $resolved->problem->type);
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $resolved->problem->status);
        self::assertSame('Bluesky takes no more video uploads right now.', $resolved->problem->detail);
    }

    public function testARefusedVideoCarriesBlueskysMessage(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new BlueskyProblems(),
            new BlueskyVideoRefusedException('Verify your email to upload videos.'),
        );
        self::assertSame('bluesky_video_refused', $resolved->problem->type);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resolved->problem->status);
        self::assertSame('Verify your email to upload videos.', $resolved->problem->detail);
    }

    public function testAnotherExceptionBelongsToAnotherModule(): void
    {
        self::assertSame(
            'internal_error',
            SingleMapperCatalog::resolve(new BlueskyProblems(), new \RuntimeException('x'))->problem->type,
        );
    }
}
