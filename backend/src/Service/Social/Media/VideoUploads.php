<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Entity\User;
use App\Service\Social\Media\Exception\MediaTypeUnsupportedException;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Exception\VideoStorageFullException;
use App\Service\Social\Media\Exception\VideoTooLargeException;
use App\Service\Social\Media\Exception\VideoUploadIncompleteException;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Media\Model\VideoStorageLimitsModel;
use App\Service\Social\Media\Model\VideoUploadModel;
use App\Service\Social\Media\Support\VideoMagicBytes;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Uid\Uuid;

/** Takes a video in chunks and holds it for a day; an id that is unknown, expired or someone else's reads as absent. */
final readonly class VideoUploads
{
    private const array ACCEPTED_TYPES = ['video/mp4', 'video/quicktime', 'video/webm'];
    private const int LIFETIME_SECONDS = 86_400;

    public function __construct(
        private VideoFiles $files,
        private VideoSizeCap $sizeCap,
        #[Autowire(service: VideoStorageLimitsModel::class)]
        private VideoStorageLimitsModel $limits,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Refuses a declared type early; at finish only the bytes count.
     *
     * @throws MediaTypeUnsupportedException
     */
    public function assertAcceptedType(string $mimeType): void
    {
        if (!\in_array($mimeType, self::ACCEPTED_TYPES, true)) {
            throw new MediaTypeUnsupportedException('Only MP4, QuickTime and WebM videos can be posted.');
        }
    }

    /**
     * @throws VideoTooLargeException
     * @throws VideoStorageFullException
     */
    public function startUpload(User $user, VideoFactsModel $facts): VideoUploadModel
    {
        $maxBytes = $this->sizeCap->readMaxBytes();
        if ($facts->sizeBytes > $maxBytes) {
            throw new VideoTooLargeException('The video is larger than ' . $maxBytes . ' bytes.');
        }
        $ownerId = $user->requireId();
        $this->assertRoomFor($ownerId, $facts->sizeBytes);

        $upload = new VideoUploadModel(Uuid::v7()->toRfc4122(), $ownerId, $facts, $this->expiryFromNow(), null);
        $this->files->saveUpload($upload);

        return $upload;
    }

    /**
     * @param resource $body
     *
     * @throws StagedMediaNotFoundException
     * @throws VideoUploadIncompleteException
     */
    public function saveChunk(User $user, string $id, int $number, mixed $body): void
    {
        $upload = $this->requireUpload($user->requireId(), $id);
        if (null !== $upload->mimeType) {
            throw new VideoUploadIncompleteException('The upload is already finished.');
        }
        if (!$upload->hasChunk($number)) {
            throw new VideoUploadIncompleteException('The upload has no chunk ' . $number . '.');
        }

        $this->files->writeChunk($upload, $number, $body);
    }

    /**
     * @throws StagedMediaNotFoundException
     * @throws VideoUploadIncompleteException
     * @throws MediaTypeUnsupportedException
     */
    public function finishUpload(User $user, string $id): StagedVideoModel
    {
        $upload = $this->requireUpload($user->requireId(), $id);
        if (null !== $upload->mimeType) {
            return $this->buildVideo($upload, $upload->mimeType);
        }
        if (!$this->files->hasEveryChunk($upload)) {
            throw new VideoUploadIncompleteException('Not every chunk has arrived.');
        }

        $firstBytes = (string) file_get_contents($this->files->videoPath($upload), length: 64);
        $mimeType = VideoMagicBytes::detectType($firstBytes);
        if (null === $mimeType) {
            $this->files->removeUpload($upload->ownerId, $upload->id);

            throw new MediaTypeUnsupportedException('Only MP4, QuickTime and WebM videos can be posted.');
        }
        $this->files->saveUpload($upload->withMimeType($mimeType));

        return $this->buildVideo($upload, $mimeType);
    }

    /** @throws StagedMediaNotFoundException */
    public function removeUpload(User $user, string $id): void
    {
        $upload = $this->requireUpload($user->requireId(), $id);
        $this->files->removeUpload($upload->ownerId, $upload->id);
    }

    public function findVideo(int $ownerId, string $id): ?StagedVideoModel
    {
        $upload = $this->findUpload($ownerId, $id);

        return null === $upload?->mimeType ? null : $this->buildVideo($upload, $upload->mimeType);
    }

    /** @throws StagedMediaNotFoundException */
    public function keepForAnotherDay(int $ownerId, string $id): void
    {
        $this->files->saveUpload($this->requireUpload($ownerId, $id)->withExpiresAt($this->expiryFromNow()));
    }

    /**
     * Removes expired uploads, and after a day those whose facts cannot be read.
     *
     * @throws IOException
     */
    public function pruneExpired(): int
    {
        $pruned = 0;
        foreach ($this->files->listOwnerIds() as $ownerId) {
            foreach ($this->files->listUploadIds($ownerId) as $id) {
                if ($this->isPrunable($ownerId, $id)) {
                    $this->files->removeUpload($ownerId, $id);
                    ++$pruned;
                }
            }
        }

        return $pruned;
    }

    private function isPrunable(int $ownerId, string $id): bool
    {
        $upload = $this->files->findUpload($ownerId, $id);
        if (null !== $upload) {
            return $upload->isExpiredAt($this->clock->now());
        }
        $modifiedAt = $this->files->findModificationTime($ownerId, $id);

        return null !== $modifiedAt && $modifiedAt <= $this->clock->now()->getTimestamp() - self::LIFETIME_SECONDS;
    }

    /** @throws VideoStorageFullException */
    private function assertRoomFor(int $ownerId, int $sizeBytes): void
    {
        if ($this->countStagedBytes($ownerId) + $sizeBytes > $this->limits->maxBytesPerUser) {
            throw new VideoStorageFullException('Your staged videos would pass their limit.');
        }
        $freeBytes = $this->files->measureFreeBytes();
        if (null !== $freeBytes && $freeBytes - $sizeBytes < $this->limits->minFreeBytes) {
            throw new VideoStorageFullException('The server has too little free space.');
        }
    }

    private function countStagedBytes(int $ownerId): int
    {
        $bytes = 0;
        foreach ($this->files->listUploadIds($ownerId) as $id) {
            $bytes += $this->findUpload($ownerId, $id)->facts->sizeBytes ?? 0;
        }

        return $bytes;
    }

    /** @throws StagedMediaNotFoundException */
    private function requireUpload(int $ownerId, string $id): VideoUploadModel
    {
        return $this->findUpload($ownerId, $id)
            ?? throw new StagedMediaNotFoundException('No staged video ' . $id . '.');
    }

    private function findUpload(int $ownerId, string $id): ?VideoUploadModel
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $upload = $this->files->findUpload($ownerId, $id);

        return null === $upload || $upload->isExpiredAt($this->clock->now()) ? null : $upload;
    }

    private function buildVideo(VideoUploadModel $upload, string $mimeType): StagedVideoModel
    {
        return new StagedVideoModel(
            $upload->id,
            $upload->ownerId,
            $mimeType,
            $this->files->videoPath($upload),
            $upload->facts,
        );
    }

    private function expiryFromNow(): \DateTimeImmutable
    {
        return $this->clock->now()->modify('+' . self::LIFETIME_SECONDS . ' seconds');
    }
}
