<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Media;

use App\Entity\User;
use App\Service\Outbound\Image\Exception\GuardedImageRejectedException;
use App\Service\Outbound\Image\Exception\GuardedImageUnavailableException;
use App\Service\Outbound\Image\GuardedImageDownloader\GuardedImageDownloaderInterface;
use App\Service\Outbound\Image\ImageFitter\GdImageFitter;
use App\Service\Outbound\Image\Model\DownloadedImageModel;
use App\Service\Social\Media\Exception\MediaTooLargeException;
use App\Service\Social\Media\Exception\MediaTypeUnsupportedException;
use App\Service\Social\Media\Exception\NotAnImageUrlException;
use App\Service\Social\Media\MediaStaging;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\StagedMediaStore;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\PngImageFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class MediaStagingTest extends TestCase
{
    use AssignsEntityIds;

    private const int USER_ID = 7;

    public function testAJpegIsStagedNormalisedWithItsDimensionsAndPreview(): void
    {
        $bytes = (string) file_get_contents(__DIR__ . '/../../../Fixtures/Image/orientation-6-with-gps.jpg');

        $staged = $this->staging($this->createStub(GuardedImageDownloaderInterface::class))
            ->stageBytes($this->user(), $bytes);

        self::assertSame('image/jpeg', $staged->mimeType);
        self::assertSame(MediaType::Image, $staged->type);
        self::assertSame(self::USER_ID, $staged->ownerId);
        self::assertFalse($staged->animated);
        self::assertSame([20, 40], [$staged->width, $staged->height]);
        self::assertStringStartsWith('data:image/jpeg;base64,', $staged->preview);
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($staged->bytes));
        self::assertArrayNotHasKey('GPSLatitude', \is_array($exif) ? $exif : []);
    }

    public function testAStagedPngCarriesNoExif(): void
    {
        $png = PngImageFactory::bytes(4, 4);
        $exif = pack('N', 4) . 'eXIf' . 'GPS!' . pack('N', crc32('eXIfGPS!'));
        $tagged = substr($png, 0, 33) . $exif . substr($png, 33);

        $staged = $this->staging($this->createStub(GuardedImageDownloaderInterface::class))
            ->stageBytes($this->user(), $tagged);

        self::assertStringNotContainsString('eXIf', $staged->bytes);
        self::assertSame([4, 4], [$staged->width, $staged->height]);
    }

    public function testTheTypeComesFromTheBytesNotFromAClaim(): void
    {
        $staging = $this->staging($this->createStub(GuardedImageDownloaderInterface::class));

        $png = $staging->stageBytes($this->user(), PngImageFactory::bytes(4, 4));

        self::assertSame('image/png', $png->mimeType);
        $padding = str_repeat("\0", 20);
        $avif = "\x00\x00\x00\x1cftypavif" . $padding;
        $heic = "\x00\x00\x00\x1cftypheic" . $padding;
        foreach ([$avif, $heic, 'random'] as $unsupported) {
            try {
                $staging->stageBytes($this->user(), $unsupported);
                self::fail('Expected MediaTypeUnsupportedException.');
            } catch (MediaTypeUnsupportedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAnUnreadableHeaderIsUnsupported(): void
    {
        $this->expectException(MediaTypeUnsupportedException::class);

        $this->staging($this->createStub(GuardedImageDownloaderInterface::class))
            ->stageBytes($this->user(), "\x89PNG" . 'garbage');
    }

    public function testOverTwentyMegabytesIsRefused(): void
    {
        $this->expectException(MediaTooLargeException::class);

        $this->staging($this->createStub(GuardedImageDownloaderInterface::class))
            ->stageBytes($this->user(), PngImageFactory::bytes(2, 2) . str_repeat("\0", MediaStaging::MAX_BYTES));
    }

    public function testOverTwentyFourMegapixelsIsRefusedBeforeDecoding(): void
    {
        $dimensions = pack('NN', 6_001, 4_000) . "\x08\x02\x00\x00\x00";
        $header = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $dimensions . "\0\0\0\0";

        $this->expectException(MediaTooLargeException::class);

        $this->staging($this->createStub(GuardedImageDownloaderInterface::class))
            ->stageBytes($this->user(), $header);
    }

    public function testAnAnimatedGifIsRefusedUntilGifsArrive(): void
    {
        $gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF";
        for ($frame = 0; $frame < 2; $frame++) {
            $gif .= "\x21\xF9\x04\x00\x0A\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        }

        $this->expectException(MediaTypeUnsupportedException::class);

        $this->staging($this->createStub(GuardedImageDownloaderInterface::class))
            ->stageBytes($this->user(), $gif . "\x3B");
    }

    public function testAUrlIsFetchedThroughTheGuardedDownloader(): void
    {
        $png = PngImageFactory::bytes(4, 4);
        $downloader = $this->createMock(GuardedImageDownloaderInterface::class);
        $downloader->expects($this->once())
            ->method('downloadUpTo')
            ->with('https://example.com/a.png', 20_000_000)
            ->willReturn(new DownloadedImageModel('https://example.com/a.png', $png, 'image/png'));

        $staged = $this->staging($downloader)->stageUrl($this->user(), 'https://example.com/a.png');

        self::assertSame('image/png', $staged->mimeType);
        self::assertSame(self::USER_ID, $staged->ownerId);
    }

    public function testAUrlThatIsNotAnImageSaysSo(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('downloadUpTo')->willThrowException(new GuardedImageRejectedException('no'));

        $this->expectException(NotAnImageUrlException::class);

        $this->staging($downloader)->stageUrl($this->user(), 'https://example.com/page');
    }

    public function testAUrlThatCannotBeFetchedStaysText(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('downloadUpTo')->willThrowException(new GuardedImageUnavailableException('gone'));

        $this->expectException(NotAnImageUrlException::class);

        $this->staging($downloader)->stageUrl($this->user(), 'https://example.com/gone.png');
    }

    public function testTheFitterDecodesEverythingStagingAccepts(): void
    {
        $default = (new \ReflectionMethod(GdImageFitter::class, '__construct'))
            ->getParameters()[0]->getDefaultValue();

        self::assertSame(MediaStaging::MAX_PIXELS, $default);
    }

    public function testAStagedImageCanBeReadBackByItsOwner(): void
    {
        $store = new StagedMediaStore(new ArrayAdapter());
        $staging = new MediaStaging(
            new GdImageFitter(),
            $this->createStub(GuardedImageDownloaderInterface::class),
            $store,
        );

        $staged = $staging->stageBytes($this->user(), PngImageFactory::bytes(4, 4));

        self::assertEquals($staged, $store->requireOwned(self::USER_ID, $staged->id));
    }

    private function staging(GuardedImageDownloaderInterface $downloader): MediaStaging
    {
        return new MediaStaging(new GdImageFitter(), $downloader, new StagedMediaStore(new ArrayAdapter()));
    }

    private function user(): User
    {
        $user = new User('stager@example.com', new \DateTimeImmutable('2026-12-20'));
        self::assignId($user, self::USER_ID);

        return $user;
    }
}
