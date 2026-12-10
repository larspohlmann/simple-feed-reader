<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\ImageProblems;
use App\Service\Outbound\Image\Exception\ImageRefusedException;
use App\Service\Outbound\Image\Exception\ImageUnavailableException;
use App\Service\Outbound\Image\Exception\InvalidImageUrlException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;

final class ImageProblemsTest extends TestCase
{
    public function testMapsTheImageExceptionsBelow500(): void
    {
        $problems = new ImageProblems();

        $invalidUrl = SingleMapperCatalog::resolve($problems, new InvalidImageUrlException('x'));
        $unavailable = SingleMapperCatalog::resolve($problems, new ImageUnavailableException('x'));
        $refused = SingleMapperCatalog::resolve($problems, new ImageRefusedException('x'));
        $unrelated = SingleMapperCatalog::resolve($problems, new \RuntimeException('x'));

        self::assertSame(400, $invalidUrl->problem->status);
        self::assertSame(404, $unavailable->problem->status);
        self::assertSame(404, $refused->problem->status);
        self::assertSame('internal_error', $unrelated->problem->type);
    }
}
