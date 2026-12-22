<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Media;

use App\Entity\User;
use App\Service\Social\Media\Exception\MediaTypeUnsupportedException;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Exception\VideoStorageFullException;
use App\Service\Social\Media\Exception\VideoTooLargeException;
use App\Service\Social\Media\Exception\VideoUploadIncompleteException;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Media\Model\VideoStorageLimitsModel;
use App\Service\Social\Media\Model\VideoUploadModel;
use App\Service\Social\Media\VideoUploads;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\BuildsVideoUploads;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class VideoUploadsTest extends TestCase
{
    use AssignsEntityIds;
    use BuildsVideoUploads;

    private const int OWNER_ID = 7;
    private const int STRANGER_ID = 8;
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
        new Filesystem()->remove($this->directory);
    }

    public function testChunksInAnyOrderBecomeTheFile(): void
    {
        $uploads = $this->uploads();
        $source = self::video(20_000_000);
        $upload = $this->start($uploads, 20_000_000);

        self::assertSame(3, $upload->countChunks());
        self::assertSame(4_000_000, $upload->expectedChunkBytes(3));
        foreach ([3, 1, 2] as $number) {
            $this->save($uploads, $upload, $number, self::chunk($source, $number));
        }
        $video = $uploads->finishUpload($this->user(), $upload->id);

        self::assertSame(hash('sha256', $source), hash_file('sha256', $video->path));
        self::assertSame(['video/mp4', self::OWNER_ID], [$video->mimeType, $video->ownerId]);
        self::assertSame(20_000_000, $video->facts->sizeBytes);
    }

    public function testAChunkSentTwiceReplacesTheFirst(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);

        $this->save($uploads, $upload, 1, str_repeat('x', 100));
        $this->save($uploads, $upload, 1, self::video(100));
        $video = $uploads->finishUpload($this->user(), $upload->id);

        self::assertSame(self::video(100), file_get_contents($video->path));
    }

    #[DataProvider('wrongChunks')]
    public function testAWrongChunkIsRefusedAndNotCounted(int $number, int $length): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 20_000_000);
        $source = self::video(20_000_000);
        $this->save($uploads, $upload, 1, self::chunk($source, 1));
        $this->save($uploads, $upload, 3, self::chunk($source, 3));

        try {
            $this->save($uploads, $upload, $number, str_repeat('x', $length));
            self::fail('The chunk was taken.');
        } catch (VideoUploadIncompleteException) {
        }

        $this->expectException(VideoUploadIncompleteException::class);
        $uploads->finishUpload($this->user(), $upload->id);
    }

    /** @return iterable<string, array{int, int}> */
    public static function wrongChunks(): iterable
    {
        yield 'one byte short' => [2, VideoUploadModel::CHUNK_BYTES - 1];
        yield 'one byte long' => [2, VideoUploadModel::CHUNK_BYTES + 1];
        yield 'number 0' => [0, VideoUploadModel::CHUNK_BYTES];
        yield 'number 4 of 3' => [4, VideoUploadModel::CHUNK_BYTES];
    }

    public function testATooLongChunkDoesNotReachItsNeighbour(): void
    {
        $uploads = $this->uploads();
        $source = self::video(20_000_000);
        $upload = $this->start($uploads, 20_000_000);
        $this->save($uploads, $upload, 1, self::chunk($source, 1));
        $this->save($uploads, $upload, 3, self::chunk($source, 3));

        try {
            $this->save($uploads, $upload, 2, str_repeat('x', VideoUploadModel::CHUNK_BYTES + 1));
            self::fail('The chunk was taken.');
        } catch (VideoUploadIncompleteException) {
        }
        $this->save($uploads, $upload, 2, self::chunk($source, 2));
        $video = $uploads->finishUpload($this->user(), $upload->id);

        self::assertSame(hash('sha256', $source), hash_file('sha256', $video->path));
    }

    public function testAResentChunkThatIsCutOffNoLongerCounts(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $this->save($uploads, $upload, 1, self::video(100));

        try {
            $this->save($uploads, $upload, 1, self::video(99));
            self::fail('The chunk was taken.');
        } catch (VideoUploadIncompleteException) {
        }

        $this->expectException(VideoUploadIncompleteException::class);
        $uploads->finishUpload($this->user(), $upload->id);
    }

    public function testFinishingWithAMissingChunkIsRefused(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 20_000_000);
        $this->save($uploads, $upload, 1, self::chunk(self::video(20_000_000), 1));

        $this->expectException(VideoUploadIncompleteException::class);
        $uploads->finishUpload($this->user(), $upload->id);
    }

    public function testFinishingTwiceAnswersTheSame(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $this->save($uploads, $upload, 1, self::video(100));

        $first = $uploads->finishUpload($this->user(), $upload->id);
        $second = $uploads->finishUpload($this->user(), $upload->id);

        self::assertEquals($first, $second);
    }

    public function testAFinishedVideoTakesNoMoreChunks(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $this->save($uploads, $upload, 1, self::video(100));
        $video = $uploads->finishUpload($this->user(), $upload->id);

        try {
            $this->save($uploads, $upload, 1, str_repeat('x', 100));
            self::fail('The chunk was taken.');
        } catch (VideoUploadIncompleteException) {
        }

        self::assertSame(self::video(100), file_get_contents($video->path));
    }

    public function testTheTypeIsReadFromTheFileNotTheRequest(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $this->save($uploads, $upload, 1, str_pad("\0\0\0\x20ftypqt  ", 100, "\0"));

        self::assertSame('video/quicktime', $uploads->finishUpload($this->user(), $upload->id)->mimeType);
    }

    public function testAFinishedFileThatIsNoVideoIsRefusedAndRemoved(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $this->save($uploads, $upload, 1, str_repeat('x', 100));

        try {
            $uploads->finishUpload($this->user(), $upload->id);
            self::fail('The file was taken.');
        } catch (MediaTypeUnsupportedException) {
        }

        self::assertDirectoryDoesNotExist($this->directoryOf($upload));
    }

    #[DataProvider('declaredTypes')]
    public function testOnlyTheThreeVideoTypesAreDeclared(string $mimeType, bool $accepted): void
    {
        if (!$accepted) {
            $this->expectException(MediaTypeUnsupportedException::class);
        }
        $this->uploads()->assertAcceptedType($mimeType);
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function declaredTypes(): iterable
    {
        yield 'mp4' => ['video/mp4', true];
        yield 'quicktime' => ['video/quicktime', true];
        yield 'webm' => ['video/webm', true];
        yield 'matroska' => ['video/x-matroska', false];
        yield 'gif' => ['image/gif', false];
    }

    public function testAnotherUsersUploadReadsAsAbsent(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $this->save($uploads, $upload, 1, self::video(100));
        $uploads->finishUpload($this->user(), $upload->id);
        $stranger = $this->user(self::STRANGER_ID);

        $refused = 0;
        foreach (
            [
                fn () => $uploads->saveChunk($stranger, $upload->id, 1, self::stream('x')),
                fn () => $uploads->finishUpload($stranger, $upload->id),
                fn () => $uploads->removeUpload($stranger, $upload->id),
                fn () => $uploads->keepForAnotherDay(self::STRANGER_ID, $upload->id),
            ] as $attempt
        ) {
            try {
                $attempt();
            } catch (StagedMediaNotFoundException) {
                ++$refused;
            }
        }

        self::assertSame(4, $refused);
        self::assertNull($uploads->findVideo(self::STRANGER_ID, $upload->id));
        self::assertNotNull($uploads->findVideo(self::OWNER_ID, $upload->id));
    }

    public function testAnIdThatIsNoUuidNeverReachesAPath(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $sideways = '../' . self::OWNER_ID . '/' . $upload->id;

        self::assertNull($uploads->findVideo(self::OWNER_ID, $sideways));
        $this->expectException(StagedMediaNotFoundException::class);
        $uploads->removeUpload($this->user(), $sideways);
    }

    public function testAnUnfinishedUploadIsNoVideoYet(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);

        self::assertNull($uploads->findVideo(self::OWNER_ID, $upload->id));
    }

    public function testRemovingAnUploadDeletesItsFiles(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $this->save($uploads, $upload, 1, self::video(100));

        $uploads->removeUpload($this->user(), $upload->id);

        self::assertDirectoryDoesNotExist($this->directoryOf($upload));
    }

    #[DataProvider('sizes')]
    public function testTheSizeIsRefusedAtTheStart(int $sizeBytes, bool $starts): void
    {
        if (!$starts) {
            $this->expectException(VideoTooLargeException::class);
        }
        $upload = $this->start($this->uploads(), $sizeBytes);

        self::assertSame($sizeBytes, $upload->facts->sizeBytes);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function sizes(): iterable
    {
        yield 'at the cap' => [60_000_000, true];
        yield 'one over' => [60_000_001, false];
    }

    public function testTheUsersQuotaCountsUnfinishedUploads(): void
    {
        $uploads = $this->uploads(new VideoStorageLimitsModel(maxBytesPerUser: 100, minFreeBytes: 0));
        $this->start($uploads, 60);
        $this->start($uploads, 40);

        $this->expectException(VideoStorageFullException::class);
        $this->start($uploads, 1);
    }

    public function testExpiredUploadsAndOtherUsersDoNotCountAgainstTheQuota(): void
    {
        $uploads = $this->uploads(new VideoStorageLimitsModel(maxBytesPerUser: 100, minFreeBytes: 0));
        $this->start($uploads, 100);
        $uploads->startUpload($this->user(self::STRANGER_ID), self::facts(100));
        $this->clock->modify('+24 hours +1 second');

        self::assertSame(100, $this->start($uploads, 100)->facts->sizeBytes);
    }

    public function testAnUploadThatWouldFillTheDiskIsRefused(): void
    {
        $uploads = $this->uploads(new VideoStorageLimitsModel(minFreeBytes: \PHP_INT_MAX));

        $this->expectException(VideoStorageFullException::class);
        $this->start($uploads, 100);
    }

    public function testAnUploadExpiresAfterADayAndIsPruned(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $this->save($uploads, $upload, 1, self::video(100));
        $uploads->finishUpload($this->user(), $upload->id);
        self::assertSame(0, $uploads->pruneExpired());

        $this->clock->modify('+24 hours +1 second');

        self::assertNull($uploads->findVideo(self::OWNER_ID, $upload->id));
        self::assertSame(1, $uploads->pruneExpired());
        self::assertDirectoryDoesNotExist($this->directoryOf($upload));
    }

    public function testKeepingAVideoMovesItsExpiry(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        $this->save($uploads, $upload, 1, self::video(100));
        $uploads->finishUpload($this->user(), $upload->id);
        $this->clock->modify('+23 hours');

        $uploads->keepForAnotherDay(self::OWNER_ID, $upload->id);
        $this->clock->modify('+23 hours');

        self::assertNotNull($uploads->findVideo(self::OWNER_ID, $upload->id));
        self::assertSame(0, $uploads->pruneExpired());
    }

    #[DataProvider('unreadableFacts')]
    public function testUnreadableFactsReadAsAbsentAndArePrunedAfterADay(string $contents): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 100);
        file_put_contents($this->directoryOf($upload) . '/facts.json', $contents);

        self::assertNull($uploads->findVideo(self::OWNER_ID, $upload->id));
        self::assertSame(0, $uploads->pruneExpired());
        $this->clock->modify('+24 hours +1 minute');

        self::assertSame(1, $uploads->pruneExpired());
        self::assertDirectoryDoesNotExist($this->directoryOf($upload));
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableFacts(): iterable
    {
        yield 'cut off' => ['{"sizeBytes":1'];
        yield 'not an object' => ['5'];
        yield 'a size that is text' => ['{"sizeBytes":"100","expiresAt":1,"mimeType":null}'];
        yield 'no expiry' => ['{"sizeBytes":100,"mimeType":null}'];
    }

    public function testADirectoryThatDoesNotExistHoldsNothingToPrune(): void
    {
        self::assertSame(0, $this->uploads()->pruneExpired());
    }

    public function testStagingDoesNotHoldTheFileInMemory(): void
    {
        $uploads = $this->uploads();
        $upload = $this->start($uploads, 60_000_000);
        $full = self::zeroStream(VideoUploadModel::CHUNK_BYTES);
        $first = self::zeroStream(VideoUploadModel::CHUNK_BYTES);
        fwrite($first, self::MP4_HEADER);
        $last = self::zeroStream($upload->expectedChunkBytes(8));

        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        for ($number = 1; $number <= 8; ++$number) {
            $chunk = match ($number) {
                1 => $first,
                8 => $last,
                default => $full,
            };
            rewind($chunk);
            $uploads->saveChunk($this->user(), $upload->id, $number, $chunk);
        }
        $uploads->finishUpload($this->user(), $upload->id);

        self::assertLessThan(12_000_000, memory_get_peak_usage() - $before);
    }

    private function uploads(
        VideoStorageLimitsModel $limits = new VideoStorageLimitsModel(minFreeBytes: 0),
    ): VideoUploads {
        return $this->videoUploads($this->directory, $this->clock, $limits);
    }

    private function start(VideoUploads $uploads, int $sizeBytes): VideoUploadModel
    {
        return $uploads->startUpload($this->user(), self::facts($sizeBytes));
    }

    private function save(VideoUploads $uploads, VideoUploadModel $upload, int $number, string $bytes): void
    {
        $uploads->saveChunk($this->user(), $upload->id, $number, self::stream($bytes));
    }

    private function directoryOf(VideoUploadModel $upload): string
    {
        return $this->directory . '/' . $upload->ownerId . '/' . $upload->id;
    }

    private function user(int $id = self::OWNER_ID): User
    {
        $user = new User('video-' . $id . '@example.test', new \DateTimeImmutable('2026-12-20'));
        self::assignId($user, $id);

        return $user;
    }

    private static function facts(int $sizeBytes): VideoFactsModel
    {
        return new VideoFactsModel($sizeBytes, 640, 360, 1_500);
    }

    private static function video(int $length): string
    {
        $block = implode('', array_map(static fn (int $seed): string => hash('sha256', (string) $seed), range(1, 16)));

        return substr(self::MP4_HEADER . str_repeat($block, intdiv($length, \strlen($block)) + 1), 0, $length);
    }

    private static function chunk(string $source, int $number): string
    {
        return substr($source, ($number - 1) * VideoUploadModel::CHUNK_BYTES, VideoUploadModel::CHUNK_BYTES);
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
    private static function zeroStream(int $length)
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        ftruncate($stream, max(0, $length));

        return $stream;
    }
}
