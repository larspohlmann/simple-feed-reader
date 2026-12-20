<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Worker\PruneSocialCaches;
use App\Tests\Support\PruneableCachePool;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class PruneSocialCachesTest extends TestCase
{
    public function testEveryPoolIsPruned(): void
    {
        $stagedMedia = new PruneableCachePool();
        $postKeys = new PruneableCachePool();

        $verdict = new PruneSocialCaches($stagedMedia, $postKeys, new NullLogger())();

        self::assertSame(RunVerdict::Worked, $verdict);
        self::assertSame([1, 1], [$stagedMedia->prunes, $postKeys->prunes]);
    }

    public function testAPoolThatFailsToPruneFailsTheRunButTheOthersAreStillPruned(): void
    {
        $healthy = new PruneableCachePool();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with($this->anything(), ['pool' => 'social.staged_media.cache']);

        $verdict = new PruneSocialCaches(new PruneableCachePool(prunesCleanly: false), $healthy, $logger)();

        self::assertSame(RunVerdict::Failed, $verdict);
        self::assertSame(1, $healthy->prunes);
    }

    public function testPoolsThatCannotBePrunedAreLeftAlone(): void
    {
        self::assertSame(RunVerdict::NothingDue, new PruneSocialCaches(
            new ArrayAdapter(),
            new ArrayAdapter(),
            new NullLogger(),
        )());
    }
}
