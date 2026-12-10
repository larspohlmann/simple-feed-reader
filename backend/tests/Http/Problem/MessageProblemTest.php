<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem;

use App\Http\Problem\MessageProblem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class MessageProblemTest extends TestCase
{
    public function testTheDetailIsTheExceptionsMessage(): void
    {
        $problem = (new MessageProblem('backup_does_not_fit', 'The backup does not fit', Response::HTTP_CONFLICT))
            ->buildProblem(new \DomainException('Too many feeds.'));

        self::assertSame(
            [
                'type' => 'backup_does_not_fit',
                'title' => 'The backup does not fit',
                'status' => Response::HTTP_CONFLICT,
                'detail' => 'Too many feeds.',
            ],
            $problem->toArray(),
        );
    }
}
