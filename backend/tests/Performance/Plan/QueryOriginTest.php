<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class QueryOriginTest extends TestCase
{
    public function testTheFirstRepositoryFrameNamesTheStatement(): void
    {
        $backtrace = [
            ['class' => 'Doctrine\\DBAL\\Connection', 'function' => 'executeQuery'],
            ['class' => 'App\\Service\\Content\\Reader\\ReaderService', 'function' => 'unread'],
            ['class' => 'App\\Repository\\UnreadCountRepository', 'function' => 'perSubscription'],
            ['class' => 'App\\Repository\\Other', 'function' => 'second'],
        ];

        self::assertSame('UnreadCountRepository::perSubscription', QueryOrigin::fromBacktrace($backtrace));
    }

    public function testItFallsBackToTheFirstAppFrame(): void
    {
        $backtrace = [
            ['function' => 'array_map'],
            ['class' => 'Doctrine\\DBAL\\Connection', 'function' => 'executeQuery'],
            ['class' => 'App\\Service\\Operations\\Jobs\\Sweeper', 'function' => 'sweep'],
        ];

        self::assertSame('Sweeper::sweep', QueryOrigin::fromBacktrace($backtrace));
    }

    public function testItThrowsWithoutAnAppFrame(): void
    {
        $this->expectException(\LogicException::class);

        QueryOrigin::fromBacktrace([['class' => 'Doctrine\\DBAL\\Connection', 'function' => 'executeQuery']]);
    }
}
