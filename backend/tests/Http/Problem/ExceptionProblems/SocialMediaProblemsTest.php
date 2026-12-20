<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\SocialMediaProblems;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class SocialMediaProblemsTest extends TestCase
{
    public function testAStillProcessingGifIsAnExpectedUnavailableProblemWithARetryHint(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new SocialMediaProblems(),
            new MediaStillProcessingException('Mastodon is still processing the animation.'),
        );

        self::assertSame('social_media_processing', $resolved->problem->type);
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $resolved->problem->status);
        self::assertSame('Mastodon is still processing the animation.', $resolved->problem->detail);
        self::assertSame(['Retry-After' => '30'], $resolved->headers);
        self::assertFalse($resolved->isServerFault());
    }
}
