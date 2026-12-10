<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\ChapterProblems;
use App\Service\Content\Chapter\Exception\EmbedDescriptionUnreachableException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class ChapterProblemsTest extends TestCase
{
    public function testAnUnreachableProviderIsServiceUnavailable(): void
    {
        $resolved = SingleMapperCatalog::resolve(new ChapterProblems(), new EmbedDescriptionUnreachableException('x'));

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $resolved->problem->status);
        self::assertFalse($resolved->isServerFault());
    }

    public function testOtherExceptionsPassThrough(): void
    {
        self::assertSame(
            'internal_error',
            SingleMapperCatalog::resolve(new ChapterProblems(), new \RuntimeException('x'))->problem->type,
        );
    }
}
