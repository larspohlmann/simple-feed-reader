<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Publishing;

use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Media\StagedMediaStore;
use App\Service\Social\Media\StagedVideoStore;
use App\Service\Social\Publishing\DraftMedia;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\MediaReferenceModel;
use App\Service\Social\Publishing\Model\PostDraftModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use App\Tests\Support\BuildsVideoStaging;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class DraftMediaTest extends TestCase
{
    use BuildsVideoStaging;

    private const int OWNER = 7;
    private const string VIDEO = '0193d000-0000-7000-8000-000000000001';
    private const string OTHER_VIDEO = '0193d000-0000-7000-8000-000000000002';

    private string $directory;
    private MockClock $clock;
    private StagedVideoStore $videos;
    private StagedMediaStore $images;

    protected function setUp(): void
    {
        $this->directory = self::videoDirectory();
        $this->clock = new MockClock('now');
        $this->videos = $this->videoStore($this->directory, $this->clock);
        $this->images = new StagedMediaStore(new ArrayAdapter());
        $this->images->saveMedia(
            new StagedMediaModel('image', self::OWNER, MediaType::Image, 'image/png', 'bytes', 1, 1, false, 'data:'),
        );
        $this->stageVideo(self::VIDEO);
        $this->stageVideo(self::OTHER_VIDEO);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testAVideoAloneBecomesThePublicationsVideo(): void
    {
        $publication = $this->attach(new MediaReferenceModel(self::VIDEO, 'A cat runs'));

        self::assertSame(self::VIDEO, $publication->video?->video->id);
        self::assertSame('A cat runs', $publication->video->altText);
        self::assertSame([], $publication->media);
    }

    public function testImagesStayImages(): void
    {
        $publication = $this->attach(new MediaReferenceModel('image', 'A cat'));

        self::assertNull($publication->video);
        self::assertCount(1, $publication->media);
        self::assertSame('image', $publication->media[0]->media->id);
    }

    public function testAVideoBesideAnImageIsRefused(): void
    {
        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage('A video is posted on its own.');

        $this->attach(new MediaReferenceModel('image', ''), new MediaReferenceModel(self::VIDEO, ''));
    }

    public function testTwoVideosAreRefused(): void
    {
        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage('A video is posted on its own.');

        $this->attach(new MediaReferenceModel(self::VIDEO, ''), new MediaReferenceModel(self::OTHER_VIDEO, ''));
    }

    public function testAnExpiredVideoIsNotFound(): void
    {
        $this->clock->modify('+2 days');

        $this->expectException(StagedMediaNotFoundException::class);

        $this->attach(new MediaReferenceModel(self::VIDEO, ''));
    }

    public function testTheUploadKeyTellsVideosAndDescriptionsApart(): void
    {
        $key = fn (string $id, string $altText): string => (new VideoAttachmentModel(
            $this->videos->findVideo(self::OWNER, $id) ?? self::fail('No video.'),
            $altText,
        ))->uploadKey();

        self::assertSame($key(self::VIDEO, 'A'), $key(self::VIDEO, 'A'));
        self::assertNotSame($key(self::VIDEO, 'A'), $key(self::OTHER_VIDEO, 'A'));
        self::assertNotSame($key(self::VIDEO, 'A'), $key(self::VIDEO, 'B'));
    }

    private function attach(MediaReferenceModel ...$references): PublicationModel
    {
        return (new DraftMedia($this->videos, $this->images))->attachMedia(
            self::OWNER,
            new PublicationModel(new PostDraftModel('', media: array_values($references))),
        );
    }

    private function stageVideo(string $id): void
    {
        $path = $this->videos->prepareVideoPath(self::OWNER, $id);
        $facts = new VideoFactsModel(null, null, null);
        $this->videos->saveVideo(new StagedVideoModel($id, self::OWNER, 'video/mp4', $path, 4, $facts));
    }
}
