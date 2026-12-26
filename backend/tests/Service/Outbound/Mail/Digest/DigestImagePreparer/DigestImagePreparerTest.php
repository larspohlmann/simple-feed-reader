<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest\DigestImagePreparer;

use App\Entity\DigestSettings;
use App\Enum\DigestImageDelivery;
use App\Service\Outbound\Image\Exception\GuardedImageUnavailableException;
use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\GuardedImageDownloader\GuardedImageDownloaderInterface;
use App\Service\Outbound\Image\ImageResizer\ImageResizerInterface;
use App\Service\Outbound\Image\Model\DownloadedImageModel;
use App\Service\Outbound\Mail\Digest\DigestImagePreparer\DigestImagePreparer;
use App\Service\Outbound\Mail\Digest\DigestImageStore;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\EmbeddedDigestImages;
use App\Service\Outbound\Mail\Digest\LinkedDigestImages;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPartModel;
use App\Service\Outbound\Mail\Digest\Model\EmbeddedImageModel;
use App\Tests\Support\FixedPublicBaseUrl;
use App\Tests\Support\UnsavedUserSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class DigestImagePreparerTest extends TestCase
{
    private function card(?string $imageUrl, ?string $faviconUrl): DigestEntryModel
    {
        return new DigestEntryModel('T', 'Feed', '', 'https://example.com/e', null, $imageUrl, $faviconUrl);
    }

    private function model(DigestEntryModel ...$cards): DigestModel
    {
        $list = array_values($cards);

        $group = new DigestGroupModel('t', \count($list), $list, '');

        return new DigestModel([new DigestPartModel('digest.part_rules', [$group])], \count($list), '');
    }

    private function embeddedFor(DigestImageSetModel $set, string $url): EmbeddedImageModel
    {
        $source = $set->findSource($url);
        self::assertNotNull($source, "No image was embedded for {$url}.");

        foreach ($set->images as $image) {
            if ('cid:' . $image->cid === $source) {
                return $image;
            }
        }

        self::fail("The image set carries a source for {$url} but no matching EmbeddedImageModel.");
    }

    public function testDedupesASharedFaviconToOneEmbed(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturnCallback(
            static fn (string $url): DownloadedImageModel => new DownloadedImageModel($url, 'RAW', 'image/png'),
        );
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPG');
        $resizer->method('containPng')->willReturn('PNG');

        $set = $this->preparer($downloader, $resizer, new NullLogger())->prepareImages($this->model(
            $this->card('https://cdn/1.jpg', 'https://site/favicon.ico'),
            $this->card('https://cdn/2.jpg', 'https://site/favicon.ico'),
        ), UnsavedUserSettings::digest());

        // 2 distinct thumbnails + 1 shared favicon = 3 embeds, not 4.
        self::assertCount(3, $set->images);
        self::assertNotNull($set->findSource('https://cdn/1.jpg'));
        self::assertSame($set->findSource('https://site/favicon.ico'), $set->findSource('https://site/favicon.ico'));
    }

    public function testEmbedsTheImagesOfEveryPart(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturnCallback(
            static fn (string $url): DownloadedImageModel => new DownloadedImageModel($url, 'RAW', 'image/png'),
        );
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPG');
        $searches = new DigestGroupModel('rust', 1, [$this->card('https://cdn/1.jpg', null)], '');
        $rules = new DigestGroupModel('Work', 1, [$this->card('https://cdn/2.jpg', null)], '');
        $model = new DigestModel([
            new DigestPartModel('digest.part_saved_searches', [$searches]),
            new DigestPartModel('digest.part_rules', [$rules]),
        ], 2, '');

        $set = $this->preparer($downloader, $resizer, new NullLogger())
            ->prepareImages($model, UnsavedUserSettings::digest());

        self::assertNotNull($set->findSource('https://cdn/1.jpg'));
        self::assertNotNull($set->findSource('https://cdn/2.jpg'));
    }

    public function testAFetchFailureDropsThatImageOnly(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturnCallback(
            static function (string $url): DownloadedImageModel {
                if ($url === 'https://cdn/bad.jpg') {
                    throw new GuardedImageUnavailableException('boom');
                }

                return new DownloadedImageModel($url, 'RAW', 'image/png');
            },
        );
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPG');
        $resizer->method('containPng')->willReturn('PNG');

        $set = $this->preparer($downloader, $resizer, new NullLogger())->prepareImages($this->model(
            $this->card('https://cdn/bad.jpg', 'https://site/favicon.ico'),
        ), UnsavedUserSettings::digest());

        self::assertNull($set->findSource('https://cdn/bad.jpg'));
        self::assertNotNull($set->findSource('https://site/favicon.ico'));
    }

    /**
     * The failing favicon is requested first (favicons are inserted before images
     * for the same card); a broken early-exit (`break` instead of `continue`)
     * would abandon the loop and drop the image that follows it too.
     */
    public function testAFetchFailureDoesNotStopLaterImagesInTheLoop(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturnCallback(
            static function (string $url): DownloadedImageModel {
                if ($url === 'https://site/bad.ico') {
                    throw new GuardedImageUnavailableException('boom');
                }

                return new DownloadedImageModel($url, 'RAW', 'image/png');
            },
        );
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPG');
        $resizer->method('containPng')->willReturn('PNG');

        $set = $this->preparer($downloader, $resizer, new NullLogger())->prepareImages($this->model(
            $this->card('https://cdn/1.jpg', 'https://site/bad.ico'),
        ), UnsavedUserSettings::digest());

        self::assertNull($set->findSource('https://site/bad.ico'));
        self::assertNotNull($set->findSource('https://cdn/1.jpg'));
    }

    public function testAUrlSeenOnlyAsAFaviconIsResizedWithContainPngToPng(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturn(new DownloadedImageModel('u', 'RAW', 'image/png'));
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPEGBYTES');
        $resizer->method('containPng')->willReturn('PNGBYTES');

        $set = $this->preparer($downloader, $resizer, new NullLogger())
            ->prepareImages($this->model($this->card(null, 'https://site/favicon.ico')), UnsavedUserSettings::digest());

        $image = $this->embeddedFor($set, 'https://site/favicon.ico');
        self::assertSame('image/png', $image->contentType);
        self::assertSame('PNGBYTES', $image->bytes);
    }

    public function testAUrlSeenOnlyAsAnImageIsResizedWithCoverJpegToJpeg(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturn(new DownloadedImageModel('u', 'RAW', 'image/jpeg'));
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPEGBYTES');
        $resizer->method('containPng')->willReturn('PNGBYTES');

        $set = $this->preparer($downloader, $resizer, new NullLogger())
            ->prepareImages($this->model($this->card('https://cdn/1.jpg', null)), UnsavedUserSettings::digest());

        $image = $this->embeddedFor($set, 'https://cdn/1.jpg');
        self::assertSame('image/jpeg', $image->contentType);
        self::assertSame('JPEGBYTES', $image->bytes);
    }

    public function testAUrlFirstSeenAsAThumbnailStaysAThumbnailWhenLaterUsedAsAFavicon(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturn(new DownloadedImageModel('u', 'RAW', 'image/jpeg'));
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPEGBYTES');
        $resizer->method('containPng')->willReturn('PNGBYTES');

        $set = $this->preparer($downloader, $resizer, new NullLogger())->prepareImages($this->model(
            $this->card('https://shared/pic', null),
            $this->card(null, 'https://shared/pic'),
        ), UnsavedUserSettings::digest());

        $image = $this->embeddedFor($set, 'https://shared/pic');
        self::assertSame('image/jpeg', $image->contentType, 'First sighting (as a thumbnail) must win.');
    }

    public function testAUrlFirstSeenAsAFaviconStaysAFaviconWhenLaterUsedAsAThumbnail(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturn(new DownloadedImageModel('u', 'RAW', 'image/png'));
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPEGBYTES');
        $resizer->method('containPng')->willReturn('PNGBYTES');

        $set = $this->preparer($downloader, $resizer, new NullLogger())->prepareImages($this->model(
            $this->card(null, 'https://shared/pic'),
            $this->card('https://shared/pic', null),
        ), UnsavedUserSettings::digest());

        $image = $this->embeddedFor($set, 'https://shared/pic');
        self::assertSame('image/png', $image->contentType, 'First sighting (as a favicon) must win.');
    }

    public function testAnImageProcessingExceptionAlsoDropsOnlyThatImage(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturn(new DownloadedImageModel('u', 'RAW', 'image/jpeg'));
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willThrowException(new ImageProcessingException('broken image'));

        $set = $this->preparer($downloader, $resizer, new NullLogger())
            ->prepareImages($this->model($this->card('https://cdn/broken.jpg', null)), UnsavedUserSettings::digest());

        self::assertNull($set->findSource('https://cdn/broken.jpg'));
        self::assertCount(0, $set->images);
    }

    public function testAFailureIsLoggedWithTheOffendingUrl(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willThrowException(new GuardedImageUnavailableException('boom'));
        $resizer = $this->createStub(ImageResizerInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => ($context['url'] ?? null) === 'https://cdn/broken.jpg'),
        );

        $this->preparer($downloader, $resizer, $logger)
            ->prepareImages($this->model($this->card('https://cdn/broken.jpg', null)), UnsavedUserSettings::digest());
    }

    #[DataProvider('deliveries')]
    public function testTheAccountsDeliveryDecidesHowTheImagesTravel(
        DigestImageDelivery $delivery,
        ?string $imageBaseUrl,
        int $parts,
        string $source,
    ): void {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturn(new DownloadedImageModel('u', 'RAW', 'image/jpeg'));
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPG');
        $settings = $this->settings($delivery, $imageBaseUrl);

        $set = $this->preparer($downloader, $resizer, new NullLogger())
            ->prepareImages($this->model($this->card('https://cdn/1.jpg', null)), $settings);

        self::assertCount($parts, $set->images);
        self::assertSame($source, $set->findSource('https://cdn/1.jpg'));
    }

    /** @return iterable<string, array{DigestImageDelivery, ?string, int, string}> */
    public static function deliveries(): iterable
    {
        $cid = 'cid:img' . substr(hash('xxh128', 'https://cdn/1.jpg'), 0, 16);
        $name = (new DigestImageStore(new ArrayAdapter()))->saveImage(new DigestImageModel('JPG', 'image/jpeg'));
        $path = 'api/digest-images/' . $name;

        yield 'embedded' => [DigestImageDelivery::Embedded, 'https://pictures.example', 1, $cid];
        yield 'linked' => [DigestImageDelivery::Linked, null, 0, 'https://reader.example/' . $path];
        yield 'linked from the account\'s image address' => [
            DigestImageDelivery::Linked,
            'https://pictures.example',
            0,
            'https://pictures.example/' . $path,
        ];
    }

    private function settings(DigestImageDelivery $delivery, ?string $imageBaseUrl): DigestSettings
    {
        $settings = UnsavedUserSettings::digest();
        $settings->setImageDelivery($delivery);
        $settings->setImageBaseUrl($imageBaseUrl);

        return $settings;
    }

    private function preparer(
        GuardedImageDownloaderInterface $downloader,
        ImageResizerInterface $resizer,
        LoggerInterface $logger,
    ): DigestImagePreparer {
        $linked = new LinkedDigestImages(
            new DigestImageStore(new ArrayAdapter()),
            new DigestLinkBuilder(new FixedPublicBaseUrl('https://reader.example')),
            $logger,
        );

        return new DigestImagePreparer($downloader, $resizer, $logger, new EmbeddedDigestImages(), $linked);
    }
}
