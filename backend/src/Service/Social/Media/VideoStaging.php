<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Entity\User;
use App\Exception\ValidationException;
use App\Service\Social\Media\Exception\MediaTypeUnsupportedException;
use App\Service\Social\Media\Exception\VideoStorageFullException;
use App\Service\Social\Media\Exception\VideoTooLargeException;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Media\Support\VideoMagicBytes;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Uid\Uuid;

/** Takes a video as one stream, checks it by what its bytes are, and stages it for the user's next post. */
final readonly class VideoStaging
{
    public const int MAX_BYTES = 60_000_000;
    public const array ACCEPTED_TYPES = ['video/mp4', 'video/quicktime', 'video/webm'];

    public function __construct(
        private StagedVideoStore $store,
        private int $maxBytesPerUser = 1_000_000_000,
        private int $minFreeBytes = 1_000_000_000,
    ) {
    }

    /**
     * @param resource $body
     * @param int|null $announcedBytes the length the sender said the body has
     *
     * @throws VideoTooLargeException
     * @throws VideoStorageFullException
     * @throws MediaTypeUnsupportedException
     * @throws ValidationException when the body broke off
     * @throws IOException
     */
    public function stageVideo(
        User $user,
        VideoFactsModel $facts,
        mixed $body,
        ?int $announcedBytes = null,
    ): StagedVideoModel {
        $ownerId = $user->requireId();
        if (null !== $announcedBytes) {
            $this->assertWithinCap($announcedBytes);
        }
        $this->assertRoomFor($ownerId, $announcedBytes ?? self::MAX_BYTES);

        $id = Uuid::v7()->toRfc4122();
        $path = $this->store->prepareVideoPath($ownerId, $id);
        try {
            $sizeBytes = $this->copyBody($body, $path);
            $this->assertWithinCap($sizeBytes);
            $this->assertWhole($sizeBytes, $announcedBytes);
            $video = new StagedVideoModel($id, $ownerId, $this->requireVideoType($path), $path, $sizeBytes, $facts);
            $this->store->saveVideo($video);
        } catch (\Throwable $exception) {
            $this->store->removeVideo($ownerId, $id);

            throw $exception;
        }

        return $video;
    }

    /** @throws VideoTooLargeException */
    private function assertWithinCap(int $sizeBytes): void
    {
        if ($sizeBytes > self::MAX_BYTES) {
            throw new VideoTooLargeException('The video is larger than ' . self::MAX_BYTES . ' bytes.');
        }
    }

    /** @throws ValidationException */
    private function assertWhole(int $sizeBytes, ?int $announcedBytes): void
    {
        if (null !== $announcedBytes && $sizeBytes < $announcedBytes) {
            throw new ValidationException(['body' => ['The upload broke off before the whole video arrived.']]);
        }
    }

    /** @throws VideoStorageFullException */
    private function assertRoomFor(int $ownerId, int $sizeBytes): void
    {
        if ($this->store->countStagedBytes($ownerId) + $sizeBytes > $this->maxBytesPerUser) {
            throw new VideoStorageFullException('Your staged videos would pass their limit.');
        }
        $freeBytes = $this->store->measureFreeBytes();
        if (null !== $freeBytes && $freeBytes - $sizeBytes < $this->minFreeBytes) {
            throw new VideoStorageFullException('The server has too little free space.');
        }
    }

    /**
     * Stops one byte past the cap, so an endless body cannot fill the disk.
     *
     * @param resource $body
     *
     * @throws IOException
     */
    private function copyBody(mixed $body, string $path): int
    {
        $file = fopen($path, 'wb');
        if (false === $file) {
            throw new IOException('The video cannot be written.', path: $path);
        }
        $copied = stream_copy_to_stream($body, $file, self::MAX_BYTES + 1);
        $closed = fclose($file);
        if (false === $copied || !$closed) {
            throw new IOException('The video cannot be staged.', path: $path);
        }

        return $copied;
    }

    /**
     * @throws MediaTypeUnsupportedException
     * @throws IOException
     */
    private function requireVideoType(string $path): string
    {
        $firstBytes = file_get_contents($path, length: 64);
        if (false === $firstBytes) {
            throw new IOException('The video cannot be read.', path: $path);
        }
        $mimeType = VideoMagicBytes::detectType($firstBytes);
        if (null === $mimeType) {
            throw new MediaTypeUnsupportedException('Only MP4, QuickTime and WebM videos can be posted.');
        }

        return $mimeType;
    }
}
