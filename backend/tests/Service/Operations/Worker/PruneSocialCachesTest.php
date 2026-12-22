<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Entity\User;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Worker\PruneSocialCaches;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Media\VideoUploads;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\BuildsVideoUploads;
use App\Tests\Support\PruneableCachePool;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class PruneSocialCachesTest extends TestCase
{
    use AssignsEntityIds;
    use BuildsVideoUploads;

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

    public function testExpiredVideoUploadsAreRemovedAndFreshOnesKept(): void
    {
        $videos = $this->videos();
        $user = new User('prune-video@example.test', new \DateTimeImmutable('2026-12-20'));
        self::assignId($user, 7);
        $expired = $videos->startUpload($user, new VideoFactsModel(100, null, null, null));
        $this->clock->modify('+23 hours');
        $fresh = $videos->startUpload($user, new VideoFactsModel(100, null, null, null));
        $this->clock->modify('+2 hours');

        $verdict = $this->pruneOnlyVideos($videos, new NullLogger());

        self::assertSame(RunVerdict::Worked, $verdict);
        self::assertDirectoryDoesNotExist($this->directory . '/7/' . $expired->id);
        self::assertDirectoryExists($this->directory . '/7/' . $fresh->id);
    }

    public function testAVideoDirectoryThatCannotBeReadFailsTheRunWithAWarning(): void
    {
        file_put_contents($this->directory, 'a file where the directory should be');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Social videos not pruned');

        self::assertSame(RunVerdict::Failed, $this->pruneOnlyVideos($this->videos(), $logger));
    }

    private function pruneOnlyVideos(VideoUploads $videos, LoggerInterface $logger): RunVerdict
    {
        $pruning = new PruneSocialCaches(
            new ArrayAdapter(),
            new ArrayAdapter(),
            new ArrayAdapter(),
            new ArrayAdapter(),
            $videos,
            $logger,
        );
        $verdict = $pruning();
        self::assertInstanceOf(RunVerdict::class, $verdict);

        return $verdict;
    }

    private function videos(): VideoUploads
    {
        return $this->videoUploads($this->directory, $this->clock);
    }
}
