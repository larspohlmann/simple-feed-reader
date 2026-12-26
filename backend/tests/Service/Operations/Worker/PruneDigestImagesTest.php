<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Worker\PruneDigestImages;
use App\Tests\Support\PruneableCachePool;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class PruneDigestImagesTest extends TestCase
{
    public function testTheImagePoolIsPruned(): void
    {
        $pool = new PruneableCachePool();

        self::assertSame(RunVerdict::Worked, new PruneDigestImages($pool, new NullLogger())());
        self::assertSame(1, $pool->prunes);
    }

    public function testAPoolThatFailsToPruneFailsTheRunWithAWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('Digest images not pruned', ['pool' => 'digest.image.cache']);

        $verdict = new PruneDigestImages(new PruneableCachePool(prunesCleanly: false), $logger)();

        self::assertSame(RunVerdict::Failed, $verdict);
    }

    public function testAPoolThatCannotBePrunedIsLeftAlone(): void
    {
        self::assertSame(RunVerdict::NothingDue, new PruneDigestImages(new ArrayAdapter(), new NullLogger())());
    }
}
