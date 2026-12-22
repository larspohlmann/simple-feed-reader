<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Media;

use App\Entity\User;
use App\Exception\ValidationException;
use App\Service\Social\Media\Exception\MediaTypeUnsupportedException;
use App\Service\Social\Media\Exception\VideoStorageFullException;
use App\Service\Social\Media\Exception\VideoTooLargeException;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Media\Model\VideoStorageLimitsModel;
use App\Service\Social\Media\StagedVideoStore;
use App\Service\Social\Media\VideoStaging;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\BuildsVideoStaging;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final class VideoStagingTest extends TestCase
{
    use AssignsEntityIds;
    use BuildsVideoStaging;

    private const int OWNER_ID = 7;
    private const int LATER_OWNER_ID = 8;
    private const string MP4_HEADER = "\0\0\0\x20ftypisom\0\0\x02\0";

    private string $directory;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->directory = self::videoDirectory();
        $this->clock = new MockClock();
    }

    protected function tearDown(): void
    {
        $this->restorePermissions();
        new Filesystem()->remove($this->directory);
    }

    public function testAVideoIsStagedWithItsBytesAndFacts(): void
    {
        $source = self::MP4_HEADER . random_bytes(200_000);

        $video = $this->stage($source, new VideoFactsModel(640, 360, 1_500));

        self::assertSame(hash('sha256', $source), hash_file('sha256', $video->path));
        self::assertSame(
            ['video/mp4', \strlen($source), self::OWNER_ID],
            [$video->mimeType, $video->sizeBytes, $video->ownerId],
        );
        self::assertEquals(new VideoFactsModel(640, 360, 1_500), $video->facts);
        self::assertEquals($video, $this->store()->findVideo(self::OWNER_ID, $video->id));
    }

    public function testUnknownFactsStayNull(): void
    {
        $video = $this->stage(self::MP4_HEADER);

        $found = $this->store()->findVideo(self::OWNER_ID, $video->id);

        self::assertEquals(new VideoFactsModel(null, null, null), $found?->facts);
    }

    public function testTheTypeComesFromTheBytes(): void
    {
        self::assertSame('video/quicktime', $this->stage("\0\0\0\x20ftypqt  ")->mimeType);
    }

    public function testTheCapIsSixtyMillionBytes(): void
    {
        $staged = $this->staging()->stageVideo($this->user(), self::facts(), self::zeroVideo(60_000_000));
        self::assertSame(60_000_000, $staged->sizeBytes);
        new Filesystem()->remove($this->directory);

        try {
            $this->staging()->stageVideo($this->user(), self::facts(), self::zeroVideo(60_000_001));
            self::fail('The video was taken.');
        } catch (VideoTooLargeException) {
        }

        $this->assertNothingLeft();
    }

    public function testAnEndlessBodyIsNotCopiedPastTheCap(): void
    {
        $body = self::zeroVideo(70_000_000);

        try {
            $this->staging()->stageVideo($this->user(), self::facts(), $body);
            self::fail('The video was taken.');
        } catch (VideoTooLargeException) {
        }

        self::assertSame(60_000_001, ftell($body));
    }

    public function testAnAnnouncedLengthOverTheCapIsRefusedBeforeReading(): void
    {
        $body = self::stream(self::MP4_HEADER);

        try {
            $this->staging()->stageVideo($this->user(), self::facts(), $body, 60_000_001);
            self::fail('The video was taken.');
        } catch (VideoTooLargeException) {
        }

        self::assertSame(0, ftell($body));
    }

    public function testABodyThatBrokeOffIsNotStaged(): void
    {
        try {
            $this->staging()->stageVideo($this->user(), self::facts(), self::stream(self::MP4_HEADER), 1_000);
            self::fail('The video was taken.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('body', $exception->errors);
        }

        $this->assertNothingLeft();
    }

    #[DataProvider('notVideos')]
    public function testAFileThatIsNoVideoIsRefused(string $bytes): void
    {
        try {
            $this->stage($bytes);
            self::fail('The file was taken.');
        } catch (MediaTypeUnsupportedException) {
        }

        $this->assertNothingLeft();
    }

    /** @return iterable<string, array{string}> */
    public static function notVideos(): iterable
    {
        yield 'empty' => [''];
        yield 'audio in an mp4 container' => ["\0\0\0\x20ftypM4A \0\0\x02\0"];
    }

    public function testADirectoryThatCannotBeWrittenIsNoRefusal(): void
    {
        file_put_contents($this->directory, 'a file where the directory should be');

        $this->expectException(IOException::class);
        $this->stage(self::MP4_HEADER);
    }

    public function testABodyThatCannotBeReadIsNoRefusal(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'video');
        $writeOnly = fopen($path, 'wb');
        self::assertIsResource($writeOnly);
        set_error_handler(static fn (): bool => true);

        try {
            $this->staging()->stageVideo($this->user(), self::facts(), $writeOnly);
            self::fail('The body was taken.');
        } catch (IOException) {
        } finally {
            restore_error_handler();
            unlink($path);
        }

        $this->assertNothingLeft();
    }

    public function testAUserKeepsAtMostSoManyBytes(): void
    {
        $limits = new VideoStorageLimitsModel(maxBytesPerUser: 100, minFreeBytes: 0);
        $staging = $this->videoStaging($this->store(), $limits);
        $video = str_pad(self::MP4_HEADER, 60, "\0");
        $staging->stageVideo($this->user(), self::facts(), self::stream($video), 60);
        $staging->stageVideo($this->user(self::LATER_OWNER_ID), self::facts(), self::stream($video), 60);
        $staging->stageVideo($this->user(), self::facts(), self::stream(self::MP4_HEADER), 16);

        $this->expectException(VideoStorageFullException::class);
        $staging->stageVideo($this->user(), self::facts(), self::stream(self::MP4_HEADER), 25);
    }

    public function testWithoutAnAnnouncedLengthTheWholeCapMustFit(): void
    {
        $limits = new VideoStorageLimitsModel(maxBytesPerUser: 59_999_999, minFreeBytes: 0);

        $this->expectException(VideoStorageFullException::class);
        $this->videoStaging($this->store(), $limits)
            ->stageVideo($this->user(), self::facts(), self::stream(self::MP4_HEADER));
    }

    public function testExpiredVideosDoNotCount(): void
    {
        $limits = new VideoStorageLimitsModel(maxBytesPerUser: 20, minFreeBytes: 0);
        $staging = $this->videoStaging($this->store(), $limits);
        $first = $staging->stageVideo($this->user(), self::facts(), self::stream(self::MP4_HEADER), 16);
        touch(\dirname($first->path), $this->clock->now()->getTimestamp() - 86_400);

        $second = $staging->stageVideo($this->user(), self::facts(), self::stream(self::MP4_HEADER), 16);

        self::assertSame(16, $second->sizeBytes);
    }

    public function testTheDiskKeepsFreeSpace(): void
    {
        $limits = new VideoStorageLimitsModel(minFreeBytes: \PHP_INT_MAX);

        $this->expectException(VideoStorageFullException::class);
        $this->videoStaging($this->store(), $limits)
            ->stageVideo($this->user(), self::facts(), self::stream(self::MP4_HEADER));
    }

    public function testSomeoneElsesOrASidewaysIdIsAbsent(): void
    {
        $video = $this->stage(self::MP4_HEADER);
        $store = $this->store();

        self::assertNull($store->findVideo(self::LATER_OWNER_ID, $video->id));
        self::assertNull($store->findVideo(self::OWNER_ID, '../' . self::OWNER_ID . '/' . $video->id));
        self::assertNull($store->findVideo(self::OWNER_ID, '00000000-0000-7000-8000-000000000000'));
    }

    public function testAVideoExpiresAfterADay(): void
    {
        $video = $this->stage(self::MP4_HEADER);
        $store = $this->store();
        $entry = \dirname($video->path);

        touch($entry, $this->clock->now()->getTimestamp() - 86_399);
        self::assertNotNull($store->findVideo(self::OWNER_ID, $video->id));
        self::assertSame(0, $store->pruneExpired());

        touch($entry, $this->clock->now()->getTimestamp() - 86_400);
        self::assertNull($store->findVideo(self::OWNER_ID, $video->id));
        self::assertSame(1, $store->pruneExpired());
        self::assertDirectoryDoesNotExist($entry);
    }

    #[DataProvider('unreadableFacts')]
    public function testAnEntryWithoutReadableFactsIsNoVideoAndAgesOut(?string $facts): void
    {
        $video = $this->stage(self::MP4_HEADER);
        $entry = \dirname($video->path);
        unlink($entry . '/facts.json');
        if (null !== $facts) {
            file_put_contents($entry . '/facts.json', $facts);
        }

        self::assertNull($this->store()->findVideo(self::OWNER_ID, $video->id));
        touch($entry, $this->clock->now()->getTimestamp() - 86_400);
        self::assertSame(1, $this->store()->pruneExpired());
    }

    /** @return iterable<string, array{?string}> */
    public static function unreadableFacts(): iterable
    {
        yield 'none' => [null];
        yield 'cut off' => ['{"sizeBytes":1'];
        yield 'not an object' => ['5'];
        yield 'a size that is text' => ['{"sizeBytes":"16","mimeType":"video/mp4"}'];
        yield 'no type' => ['{"sizeBytes":16}'];
    }

    public function testADirectoryThatDoesNotExistHoldsNothingToPrune(): void
    {
        self::assertSame(0, $this->store()->pruneExpired());
    }

    #[DataProvider('lockedDirectories')]
    public function testOneUnreadableEntryDoesNotStopThePruning(bool $lockTheOwner): void
    {
        $stuck = \dirname($this->stage(self::MP4_HEADER)->path);
        $later = \dirname($this->staging()
            ->stageVideo($this->user(self::LATER_OWNER_ID), self::facts(), self::stream(self::MP4_HEADER))->path);
        $dayAgo = $this->clock->now()->getTimestamp() - 86_400;
        touch($stuck, $dayAgo);
        touch($later, $dayAgo);
        $locked = $lockTheOwner ? \dirname($stuck) : $stuck;
        chmod($locked, 0);
        if (is_readable($locked)) {
            self::markTestSkipped('This user reads everything.');
        }

        try {
            $this->store()->pruneExpired();
            self::fail('The failure went unreported.');
        } catch (IOException) {
        }

        self::assertDirectoryDoesNotExist($later);
    }

    /** @return iterable<string, array{bool}> */
    public static function lockedDirectories(): iterable
    {
        yield 'an entry' => [false];
        yield "an owner's directory" => [true];
    }

    public function testStagingDoesNotHoldTheFileInMemory(): void
    {
        $body = self::zeroVideo(30_000_000);
        $staging = $this->staging();

        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        $staging->stageVideo($this->user(), self::facts(), $body);

        self::assertLessThan(2_000_000, memory_get_peak_usage() - $before);
    }

    private function store(): StagedVideoStore
    {
        return $this->videoStore($this->directory, $this->clock);
    }

    private function staging(): VideoStaging
    {
        return $this->videoStaging($this->store());
    }

    private function stage(string $bytes, ?VideoFactsModel $facts = null): StagedVideoModel
    {
        return $this->staging()->stageVideo($this->user(), $facts ?? self::facts(), self::stream($bytes));
    }

    private function assertNothingLeft(): void
    {
        self::assertSame([], glob($this->directory . '/*/*'));
    }

    private function restorePermissions(): void
    {
        $owners = glob($this->directory . '/*') ?: [];
        $entries = glob($this->directory . '/*/{,.}[!.]*', \GLOB_BRACE) ?: [];
        foreach ([...$owners, ...$entries] as $path) {
            chmod($path, 0o700);
        }
    }

    private function user(int $id = self::OWNER_ID): User
    {
        $user = new User('video-' . $id . '@example.test', new \DateTimeImmutable('2026-12-20'));
        self::assignId($user, $id);

        return $user;
    }

    private static function facts(): VideoFactsModel
    {
        return new VideoFactsModel(null, null, null);
    }

    /** @return resource */
    private static function stream(string $bytes)
    {
        $stream = fopen('php://temp', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    /** @return resource */
    private static function zeroVideo(int $length)
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        ftruncate($stream, max(0, $length));
        fwrite($stream, self::MP4_HEADER);
        rewind($stream);

        return $stream;
    }
}
