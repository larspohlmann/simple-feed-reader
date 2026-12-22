<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Worker\PruneSocialCaches;
use App\Service\Social\Media\StagedVideoStore;
use App\Tests\Support\BuildsVideoStaging;
use App\Tests\Support\PruneableCachePool;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class PruneSocialCachesTest extends TestCase
{
    use BuildsVideoStaging;

    private string $directory;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->directory = self::videoDirectory();
        $this->clock = new MockClock();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testEveryPoolIsPruned(): void
    {
        $stagedMedia = new PruneableCachePool();
        $postKeys = new PruneableCachePool();
        $instances = new PruneableCachePool();
        $uploads = new PruneableCachePool();

        $verdict = new PruneSocialCaches(
            $stagedMedia,
            $postKeys,
            $instances,
            $uploads,
            $this->videos(),
            new NullLogger(),
        )();

        self::assertSame(RunVerdict::Worked, $verdict);
        self::assertSame([1, 1, 1, 1], [$stagedMedia->prunes, $postKeys->prunes, $instances->prunes, $uploads->prunes]);
    }

    public function testAPoolThatFailsToPruneFailsTheRunButTheOthersAreStillPruned(): void
    {
        $healthy = new PruneableCachePool();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with($this->anything(), ['pool' => 'social.staged_media.cache']);

        $failing = new PruneableCachePool(prunesCleanly: false);

        $verdict = new PruneSocialCaches(
            $failing,
            $healthy,
            new PruneableCachePool(),
            new PruneableCachePool(),
            $this->videos(),
            $logger,
        )();

        self::assertSame(RunVerdict::Failed, $verdict);
        self::assertSame(1, $healthy->prunes);
    }

    public function testPoolsThatCannotBePrunedAreLeftAlone(): void
    {
        self::assertSame(RunVerdict::NothingDue, new PruneSocialCaches(
            new ArrayAdapter(),
            new ArrayAdapter(),
            new ArrayAdapter(),
            new ArrayAdapter(),
            $this->videos(),
            new NullLogger(),
        )());
    }

    public function testExpiredVideosAreRemovedAndFreshOnesKept(): void
    {
        $expired = $this->directory . '/7/expired';
        $fresh = $this->directory . '/7/fresh';
        new Filesystem()->mkdir([$expired, $fresh]);
        touch($expired, $this->clock->now()->getTimestamp() - 86_400);

        $verdict = $this->pruneOnlyVideos(new NullLogger());

        self::assertSame(RunVerdict::Worked, $verdict);
        self::assertDirectoryDoesNotExist($expired);
        self::assertDirectoryExists($fresh);
    }

    public function testAVideoDirectoryThatCannotBeReadFailsTheRunWithAWarning(): void
    {
        file_put_contents($this->directory, 'a file where the directory should be');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Social videos not pruned');

        self::assertSame(RunVerdict::Failed, $this->pruneOnlyVideos($logger));
    }

    private function pruneOnlyVideos(LoggerInterface $logger): RunVerdict
    {
        $pruning = new PruneSocialCaches(
            new ArrayAdapter(),
            new ArrayAdapter(),
            new ArrayAdapter(),
            new ArrayAdapter(),
            $this->videos(),
            $logger,
        );
        $verdict = $pruning();
        self::assertInstanceOf(RunVerdict::class, $verdict);

        return $verdict;
    }

    private function videos(): StagedVideoStore
    {
        return $this->videoStore($this->directory, $this->clock);
    }
}
